<?php
ob_start();
require_once 'config.php';
session_start();
$adminPass = 'brew2025';
if (isset($_POST['password'])) {
  if ($_POST['password'] === $adminPass)
    $_SESSION['admin'] = true;
  else
    $loginErr = true;
}
if (isset($_GET['logout'])) {
  session_destroy();
  header('Location: admin.php');
  exit;
}

// Handle AJAX status updates
if (isset($_POST['ajax']) && isset($_SESSION['admin'])) {
  $db = getDB();
  while (ob_get_level())
    ob_end_clean(); // discard any warnings/notices before JSON
  header('Content-Type: application/json');
  if ($_POST['ajax'] === 'update_order') {
    $id = (int) $_POST['id'];
    $st = $db->real_escape_string($_POST['status']);
    $curRow = $db->query("SELECT o.*, u.id as uid FROM orders o LEFT JOIN users u ON o.user_id=u.id WHERE o.id=$id")->fetch_assoc();
    $cur = $curRow['status'] ?? '';
    $terminalStatuses = ['completed','cancelled','refunded'];
    $blocked = in_array($cur, $terminalStatuses) && !in_array($st, $terminalStatuses);
    if ($blocked) {
      echo json_encode(['ok' => false, 'reason' => "Cannot move back from '$cur' to '$st'"]);
      $db->close();
      exit;
    }
    $db->query("UPDATE orders SET status='$st' WHERE id=$id");

    // ── Push order_update notification to customer on every status change ──
    if (!empty($curRow['user_id']) && $st !== 'completed') { // completed handled separately below
      $uid_notif = (int)$curRow['user_id'];
      $orderNo = str_pad($id, 5, '0', STR_PAD_LEFT);
      $statusLabels = [
        'accepted'     => 'Order Accepted — we\'re on it!',
        'preparing'    => 'Your order is being prepared ☕',
        'for_delivery' => 'Your order is out for delivery 🛵',
        'ready_pickup' => 'Your order is ready for pickup 🏪',
        'cancelled'    => 'Your order has been cancelled.',
        'refund_requested' => 'Your refund request was received.',
        'refunded'     => 'Your refund has been processed.',
      ];
      $statusMsg = $statusLabels[$st] ?? ucfirst(str_replace('_',' ',$st));
      $title_n = $db->real_escape_string("Order #$orderNo — " . ucfirst(str_replace('_',' ',$st)));
      $msg_n   = $db->real_escape_string($statusMsg);
      $db->query("INSERT INTO notifications (user_id,type,title,message,order_id,is_read,created_at)
                  VALUES ($uid_notif,'order_update','$title_n','$msg_n',$id,0,NOW())");
    }
    // ── End order_update notification ──────────────────────────────────────
    // When completing an order, fetch full invoice data to return to admin UI
    $invoice = null;
    if ($st === 'completed') {
      $o = $db->query("SELECT o.*,
                GROUP_CONCAT(JSON_OBJECT(
                    'name',m.name,'qty',oi.quantity,'size',oi.size,
                    'unit',oi.unit_price,'sub',oi.subtotal
                ) SEPARATOR '|||') as items_json
                FROM orders o
                LEFT JOIN order_items oi ON o.id=oi.order_id
                LEFT JOIN menu_items m ON oi.menu_item_id=m.id
                WHERE o.id=$id GROUP BY o.id")->fetch_assoc();
      if ($o) {
        $items = [];
        foreach (explode('|||', $o['items_json'] ?? '') as $raw) {
          $item = json_decode($raw, true);
          if ($item)
            $items[] = $item;
        }
        $invoice = [
          'order_id' => $id,
          'customer_name' => $o['customer_name'],
          'customer_email' => $o['customer_email'],
          'customer_phone' => $o['customer_phone'],
          'order_type' => $o['order_type'],
          'delivery_address' => $o['delivery_address'],
          'total' => $o['total_amount'],
          'notes' => $o['notes'],
          'created_at' => $o['created_at'],
          'items' => $items,
        ];
        // ── Push invoice notification to the customer ──────────────
        if (!empty($o['user_id'])) {
          $uid_notif = (int) $o['user_id'];
          // Guard: don't insert duplicate invoice notification for same order
          $already = $db->query("SELECT id FROM notifications WHERE user_id=$uid_notif AND type='invoice' AND order_id=$id LIMIT 1");
          if (!$already || $already->num_rows === 0) {
            $orderNo = str_pad($id, 5, '0', STR_PAD_LEFT);
            $total_fmt = number_format(floatval($o['total_amount']), 2);
            $title = $db->real_escape_string("Your invoice is ready — Order #$orderNo");
            $msg = $db->real_escape_string(
              "Your order has been completed! Total paid: \xE2\x82\xB1{$total_fmt}. " .
              "Tap to view and print your official payment invoice."
            );
            $db->query("INSERT INTO notifications (user_id,type,title,message,order_id,is_read,created_at)
                                    VALUES ($uid_notif,'invoice','$title','$msg',$id,0,NOW())");
          }
        }
        // ── End notification insert ────────────────────────────────
      }
    }
    echo json_encode(['ok' => true, 'invoice' => $invoice]);
  } elseif ($_POST['ajax'] === 'check_slot') {
    // Public booking form calls this to validate time slot availability
    $date = $db->real_escape_string($_POST['date'] ?? '');
    $time = $db->real_escape_string($_POST['time'] ?? '');
    $email = $db->real_escape_string($_POST['email'] ?? '');
    $excludeId = (int) ($_POST['exclude_id'] ?? 0);
    if (!$date || !$time) {
      echo json_encode(['ok' => false, 'reason' => 'Missing date or time']);
      $db->close();
      exit;
    }
    // Check duplicate: same person (by email) already has an active booking on that date
    if ($email) {
      $dupRes = $db->query("SELECT id FROM reservations WHERE reservation_date='$date' AND customer_email='$email' AND status!='cancelled'" . ($excludeId ? " AND id!=$excludeId" : ""));
      if ($dupRes && $dupRes->num_rows > 0) {
        echo json_encode(['ok' => false, 'reason' => 'This email already has a reservation on that date.']);
        $db->close();
        exit;
      }
    }
    // Check 30-min gap: no reservation within 30 min of requested time
    $slotTs = strtotime("$date $time");
    $dayRes = $db->query("SELECT reservation_time FROM reservations WHERE reservation_date='$date' AND status!='cancelled'" . ($excludeId ? " AND id!=$excludeId" : ""));
    if ($dayRes) {
      while ($row = $dayRes->fetch_assoc()) {
        $existTs = strtotime("$date " . $row['reservation_time']);
        if (abs($slotTs - $existTs) < 1800) {
          echo json_encode(['ok' => false, 'reason' => 'That time slot is unavailable. Please choose a time at least 30 minutes apart from existing reservations.']);
          $db->close();
          exit;
        }
      }
    }
    echo json_encode(['ok' => true]);
  } elseif ($_POST['ajax'] === 'get_booked_slots') {
    // Returns all booked time slots for a given date (for front-end to grey out options)
    $date = $db->real_escape_string($_POST['date'] ?? '');
    $excludeId = (int) ($_POST['exclude_id'] ?? 0);
    $slots = [];
    if ($date) {
      $res = $db->query("SELECT reservation_time FROM reservations WHERE reservation_date='$date' AND status!='cancelled'" . ($excludeId ? " AND id!=$excludeId" : ""));
      if ($res) {
        while ($row = $res->fetch_assoc()) {
          $slots[] = $row['reservation_time'];
        }
      }
    }
    echo json_encode(['ok' => true, 'slots' => $slots]);
  } elseif ($_POST['ajax'] === 'update_res') {
    $id = (int) $_POST['id'];
    $st = $db->real_escape_string($_POST['status']);
    // Only enforce duplicate & 1-hour gap when CONFIRMING — never block cancel/pending
    if ($st === 'confirmed') {
      $cur = $db->query("SELECT reservation_date,reservation_time,customer_email FROM reservations WHERE id=$id")->fetch_assoc();
      if ($cur) {
        $date = $cur['reservation_date'];
        $time = $cur['reservation_time'];
        $email = $db->real_escape_string($cur['customer_email'] ?? '');
        // Block if same email already has a DIFFERENT confirmed booking on the same date
        if ($email) {
          $dup = $db->query("SELECT id FROM reservations WHERE reservation_date='$date' AND customer_email='$email' AND status='confirmed' AND id!=$id");
          if ($dup && $dup->num_rows > 0) {
            echo json_encode(['ok' => false, 'reason' => 'This customer already has a confirmed reservation on that date.']);
            $db->close();
            exit;
          }
        }
        // Block exact same date+time (any email)
        $exact = $db->query("SELECT id FROM reservations WHERE reservation_date='$date' AND reservation_time='$time' AND status='confirmed' AND id!=$id");
        if ($exact && $exact->num_rows > 0) {
          echo json_encode(['ok' => false, 'reason' => 'Another reservation is already confirmed at this exact date and time.']);
          $db->close();
          exit;
        }
        // Block if another confirmed booking is within 30 min of this slot
        $slotTs = strtotime("$date $time");
        $others = $db->query("SELECT reservation_time FROM reservations WHERE reservation_date='$date' AND status='confirmed' AND id!=$id");
        if ($others) {
          while ($row = $others->fetch_assoc()) {
            $existTs = strtotime("$date " . $row['reservation_time']);
            if (abs($slotTs - $existTs) < 1800) {
              echo json_encode(['ok' => false, 'reason' => 'Time conflict: reservations must be at least 30 minutes apart.']);
              $db->close();
              exit;
            }
          }
        }
      }
    }
    $db->query("UPDATE reservations SET status='$st' WHERE id=$id");
    // ── Push reservation notification to customer ──────────────
    $resRow = $db->query("SELECT r.*, u.id as uid FROM reservations r LEFT JOIN users u ON r.user_id=u.id WHERE r.id=$id")->fetch_assoc();
    if ($resRow && !empty($resRow['uid'])) {
      $uid_notif = (int) $resRow['uid'];
      $resDate = date('F j, Y', strtotime($resRow['reservation_date']));
      $resTime = date('g:i A', strtotime($resRow['reservation_time']));
      $resId = str_pad($id, 5, '0', STR_PAD_LEFT);
      if ($st === 'confirmed') {
        $ntitle = $db->real_escape_string("Reservation #$resId Confirmed! 🎉");
        $nmsg = $db->real_escape_string("Your table for {$resRow['party_size']} on $resDate at $resTime has been confirmed. See you then!");
      } elseif ($st === 'cancelled') {
        $ntitle = $db->real_escape_string("Reservation #$resId Cancelled");
        $nmsg = $db->real_escape_string("Your reservation for $resDate at $resTime has been cancelled. Please contact us if you have questions.");
      } else {
        $ntitle = $db->real_escape_string("Reservation #$resId Update");
        $nmsg = $db->real_escape_string("Your reservation status has been updated to: $st.");
      }
      $db->query("INSERT INTO notifications (user_id,type,title,message,order_id,is_read,created_at)
                        VALUES ($uid_notif,'reservation_update','$ntitle','$nmsg',NULL,0,NOW())");
    }
    // ── End reservation notification ───────────────────────────
    echo json_encode(['ok' => true]);
  } elseif ($_POST['ajax'] === 'mark_read') {
    $id = (int) $_POST['id'];
    $db->query("UPDATE contact_messages SET is_read=1 WHERE id=$id");
    echo json_encode(['ok' => true]);
  } elseif ($_POST['ajax'] === 'get_invoice') {
    $id = (int) ($_POST['id'] ?? 0);
    $invoice = null;
    if ($id > 0) {
      $o = $db->query("SELECT o.*,
                GROUP_CONCAT(JSON_OBJECT(
                    'name',m.name,'qty',oi.quantity,'size',oi.size,
                    'unit',oi.unit_price,'sub',oi.subtotal
                ) SEPARATOR '|||') as items_json
                FROM orders o
                LEFT JOIN order_items oi ON o.id=oi.order_id
                LEFT JOIN menu_items m ON oi.menu_item_id=m.id
                WHERE o.id=$id AND o.status='completed' GROUP BY o.id")->fetch_assoc();
      if ($o) {
        $items = [];
        foreach (explode('|||', $o['items_json'] ?? '') as $raw) {
          $item = json_decode($raw, true);
          if ($item)
            $items[] = $item;
        }
        $invoice = [
          'order_id' => $id,
          'customer_name' => $o['customer_name'],
          'customer_email' => $o['customer_email'],
          'customer_phone' => $o['customer_phone'],
          'order_type' => $o['order_type'],
          'delivery_address' => $o['delivery_address'],
          'total' => $o['total_amount'],
          'notes' => $o['notes'],
          'created_at' => $o['created_at'],
          'items' => $items,
        ];
      }
    }
    echo json_encode(['ok' => !!$invoice, 'invoice' => $invoice]);
  } elseif ($_POST['ajax'] === 'delete_menu') {
    $id = (int) $_POST['id'];
    $db->query("DELETE FROM menu_items WHERE id=$id");
    echo json_encode(['ok' => true]);
  } elseif ($_POST['ajax'] === 'toggle_featured') {
    $id = (int) $_POST['id'];
    $v = (int) $_POST['val'];
    $db->query("UPDATE menu_items SET is_featured=$v WHERE id=$id");
    echo json_encode(['ok' => true]);
  } elseif ($_POST['ajax'] === 'toggle_available') {
    $id = (int) $_POST['id'];
    $v = (int) $_POST['val'];
    $db->query("UPDATE menu_items SET is_available=$v WHERE id=$id");
    echo json_encode(['ok' => true]);
  } elseif ($_POST['ajax'] === 'save_menu_item') {
    $id = (int) ($_POST['id'] ?? 0);
    $name = $db->real_escape_string(trim($_POST['name'] ?? ''));
    $cat = (int) $_POST['category_id'];
    $desc = $db->real_escape_string(trim($_POST['description'] ?? ''));
    $price = floatval($_POST['price'] ?? 0);
    $img = $db->real_escape_string(trim($_POST['image_url'] ?? ''));
    $feat = (int) ($_POST['is_featured'] ?? 0);
    $avail = (int) ($_POST['is_available'] ?? 1);
    if ($id > 0) {
      $db->query("UPDATE menu_items SET name='$name',category_id=$cat,description='$desc',base_price=$price,image_url='$img',is_featured=$feat,is_available=$avail WHERE id=$id");
    } else {
      $db->query("INSERT INTO menu_items (name,category_id,description,base_price,image_url,is_featured,is_available) VALUES ('$name',$cat,'$desc',$price,'$img',$feat,$avail)");
    }
    echo json_encode(['ok' => true]);
  }
  $db->close();
  exit;
}

if (!isset($_SESSION['admin'])): ?>
  <!DOCTYPE html>
  <html lang="en">

  <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Admin Login — Brew & Co.</title>
    <link
      href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,500;0,600;1,400&family=DM+Sans:wght@300;400;500;600&display=swap"
      rel="stylesheet">
    <style>
      * {
        margin: 0;
        padding: 0;
        box-sizing: border-box;
      }

      body {
        font-family: 'DM Sans', sans-serif;
        background: #0F0D0B;
        min-height: 100vh;
        display: flex;
        align-items: center;
        justify-content: center;
      }

      .login-box {
        background: #1E1A16;
        border: 1px solid rgba(139, 94, 60, .18);
        border-radius: 22px;
        padding: 3rem;
        width: 360px;
        text-align: center;
      }

      .login-logo {
        font-family: 'Cormorant Garamond', serif;
        font-size: 2rem;
        color: #F5ECD7;
        margin-bottom: .3rem;
      }

      .login-sub {
        font-size: 11px;
        letter-spacing: .2em;
        text-transform: uppercase;
        color: #7A6A54;
        margin-bottom: 2rem;
      }

      .login-box input {
        width: 100%;
        padding: 11px 14px;
        background: #181411;
        border: 1.5px solid rgba(139, 94, 60, .18);
        border-radius: 10px;
        font-family: 'DM Sans', sans-serif;
        font-size: 13.5px;
        color: #D4C4A8;
        outline: none;
        margin-bottom: 1rem;
      }

      .login-box input:focus {
        border-color: #8B5E3C;
      }

      .err {
        color: #F87171;
        font-size: 13px;
        margin-bottom: 1rem;
      }

      .login-btn {
        width: 100%;
        padding: 11px;
        background: #8B5E3C;
        color: #0F0D0B;
        border: none;
        border-radius: 10px;
        font-weight: 700;
        font-size: 13.5px;
        cursor: pointer;
        font-family: 'DM Sans', sans-serif;
        transition: background .2s;
      }

      .login-btn:hover {
        background: #C4956A;
      }
    </style>
  </head>

  <body>
    <div class="login-box">
      <div class="login-logo">☕ Cafe & Sync</div>
      <div class="login-sub">Admin Dashboard</div>
      <?php if (isset($loginErr)): ?>
        <p class="err">⚠ Incorrect password</p><?php endif; ?>
      <form method="POST">
        <input type="password" name="password" placeholder="Admin password" autofocus>
        <button type="submit" class="login-btn">Sign In →</button>
      </form>
    </div>
  </body>

  </html>
  <?php exit; endif;

// Fetch all data from DB
$db = getDB();

// Safe query helper — returns [] instead of fatal-crashing when a query fails
// Uses try/catch because mysqli may be configured to throw exceptions on error
function safeQuery(mysqli $db, string $sql): array {
    try {
        $res = $db->query($sql);
        if (!$res || $res === true) return [];
        return $res->fetch_all(MYSQLI_ASSOC);
    } catch (mysqli_sql_exception $e) {
        error_log('safeQuery failed: ' . $e->getMessage() . ' | SQL: ' . $sql);
        return [];
    }
}

$orders       = safeQuery($db, "SELECT o.*, GROUP_CONCAT(CONCAT(oi.quantity,'× ',m.name) SEPARATOR ', ') as items_list FROM orders o LEFT JOIN order_items oi ON o.id=oi.order_id LEFT JOIN menu_items m ON oi.menu_item_id=m.id GROUP BY o.id ORDER BY o.created_at DESC LIMIT 100");
$reservations = safeQuery($db, "SELECT * FROM reservations ORDER BY reservation_date DESC, reservation_time DESC LIMIT 100");
$messages     = safeQuery($db, "SELECT * FROM contact_messages ORDER BY created_at DESC LIMIT 100");
$menuItems    = safeQuery($db, "SELECT m.*, c.name as cat_name FROM menu_items_view m JOIN categories c ON m.category_id=c.id ORDER BY m.category_id, m.name");
$categories   = safeQuery($db, "SELECT * FROM categories ORDER BY id");

$totalOrders = count($orders);
$pendingOrders = count(array_filter($orders, fn($o) => $o['status'] === 'pending'));
$totalRevenue = array_sum(array_column(array_filter($orders, fn($o) => $o['status'] !== 'cancelled'), 'total_amount'));
$upcomingRes = count(array_filter($reservations, fn($r) => $r['reservation_date'] >= date('Y-m-d') && $r['status'] !== 'cancelled'));
$unreadMsgs = count(array_filter($messages, fn($m) => !$m['is_read']));
$db->close();
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title> Cafe & Sync — Admin Dashboard</title>
  <link
    href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,500;0,600;1,400&family=DM+Mono:wght@300;400;500&family=DM+Sans:wght@300;400;500;600&display=swap"
    rel="stylesheet">
  <style>
    :root {
      --bg: #0F0D0B;
      --surface: #181411;
      --card: #1E1A16;
      --card2: #231F1A;
      --border: rgba(139, 94, 60, 0.18);
      --border2: rgba(196, 149, 106, 0.1);
      --espresso: #2C1810;
      --mahogany: #5C3317;
      --caramel: #8B5E3C;
      --latte: #C4956A;
      --oat: #E8D5B7;
      --cream: #F5ECD7;
      --text: #D4C4A8;
      --text-dim: #7A6A54;
      --text-mute: #3D3328;
      --green: #4ADE80;
      --green-bg: rgba(74, 222, 128, 0.08);
      --yellow: #FCD34D;
      --yellow-bg: rgba(252, 211, 77, 0.08);
      --red: #F87171;
      --red-bg: rgba(248, 113, 113, 0.08);
      --blue: #7DD3FC;
      --blue-bg: rgba(125, 211, 252, 0.08);
      --shadow: rgba(0, 0, 0, 0.5);
    }

    * {
      margin: 0;
      padding: 0;
      box-sizing: border-box;
    }

    html {
      scroll-behavior: smooth;
    }

    body {
      font-family: 'DM Sans', sans-serif;
      background: var(--bg);
      color: var(--text);
      min-height: 100vh;
      display: flex;
      overflow-x: hidden;
    }

    body::before {
      content: '';
      position: fixed;
      inset: 0;
      background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 200 200' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.85' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)' opacity='0.035'/%3E%3C/svg%3E");
      pointer-events: none;
      z-index: 9999;
      opacity: 0.6;
    }

    /* ══ SIDEBAR ══ */
    .sidebar {
      width: 240px;
      flex-shrink: 0;
      background: var(--surface);
      border-right: 1px solid var(--border);
      display: flex;
      flex-direction: column;
      position: fixed;
      top: 0;
      left: 0;
      bottom: 0;
      z-index: 200;
      transition: transform 0.32s cubic-bezier(0.34, 1, 0.64, 1);
    }

    .sidebar-logo {
      padding: 28px 24px 22px;
      border-bottom: 1px solid var(--border);
    }

    .logo-main {
      font-family: 'Cormorant Garamond', serif;
      font-size: 22px;
      font-weight: 600;
      color: var(--cream);
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .logo-bean {
      animation: sway 3s ease-in-out infinite;
      display: inline-block;
    }

    @keyframes sway {

      0%,
      100% {
        transform: rotate(-5deg);
      }

      50% {
        transform: rotate(5deg);
      }
    }

    .logo-sub {
      font-size: 10px;
      font-weight: 500;
      letter-spacing: .18em;
      text-transform: uppercase;
      color: var(--text-dim);
      margin-top: 4px;
    }

    .sidebar-nav {
      flex: 1;
      padding: 16px 12px;
      overflow-y: auto;
    }

    .nav-group-label {
      font-size: 9.5px;
      font-weight: 600;
      letter-spacing: .2em;
      text-transform: uppercase;
      color: #e4e2e1(--text-mute);
      padding: 14px 12px 6px;
    }

    .nav-btn {
      display: flex;
      align-items: center;
      gap: 12px;
      width: 100%;
      padding: 10px 12px;
      background: none;
      border: none;
      border-radius: 10px;
      font-family: 'DM Sans', sans-serif;
      font-size: 13.5px;
      font-weight: 500;
      color: var(--text-dim);
      cursor: pointer;
      transition: all .18s;
      text-align: left;
      margin-bottom: 2px;
    }

    .nav-btn .ni {
      font-size: 16px;
      flex-shrink: 0;
      opacity: .7;
    }

    .nav-btn:hover {
      background: var(--card);
      color: var(--text);
    }

    .nav-btn:hover .ni {
      opacity: 1;
    }

    .nav-btn.active {
      background: rgba(196, 149, 106, .12);
      color: var(--latte);
      border: 1px solid rgba(196, 149, 106, .15);
    }

    .nav-btn.active .ni {
      opacity: 1;
    }

    .nav-badge {
      margin-left: auto;
      background: var(--red-bg);
      color: var(--red);
      border-radius: 50px;
      font-size: 10px;
      font-weight: 700;
      padding: 2px 7px;
      font-family: 'DM Mono', monospace;
    }

    .nav-badge.warn {
      background: var(--yellow-bg);
      color: var(--yellow);
    }

    .nav-badge.blue {
      background: var(--blue-bg);
      color: var(--blue);
    }

    .nav-badge.green {
      background: var(--green-bg);
      color: var(--green);
    }

    .sidebar-footer {
      padding: 16px 12px 24px;
      border-top: 1px solid var(--border);
    }

    .user-chip {
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 10px 12px;
      border-radius: 12px;
      background: var(--card);
      cursor: pointer;
    }

    .user-avatar {
      width: 32px;
      height: 32px;
      background: linear-gradient(135deg, var(--mahogany), var(--caramel));
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 14px;
      flex-shrink: 0;
    }

    .user-name {
      font-size: 13px;
      font-weight: 500;
      color: var(--text);
    }

    .user-role {
      font-size: 11px;
      color: var(--text-dim);
    }

    .sidebar-footer-links {
      display: flex;
      gap: .5rem;
      margin-top: .8rem;
      padding: 0 4px;
    }

    .sf-link {
      font-size: 11px;
      color: var(--text-dim);
      text-decoration: none;
      transition: color .2s;
    }

    .sf-link:hover {
      color: var(--latte);
    }

    /* ══ MAIN ══ */
    .main {
      flex: 1;
      margin-left: 240px;
      display: flex;
      flex-direction: column;
      min-height: 100vh;
    }

    .topbar {
      position: sticky;
      top: 0;
      z-index: 100;
      background: rgba(15, 13, 11, .88);
      backdrop-filter: blur(16px);
      border-bottom: 1px solid var(--border);
      padding: 0 32px;
      height: 64px;
      display: flex;
      align-items: center;
      gap: 16px;
    }

    .topbar-title {
      font-family: 'Cormorant Garamond', serif;
      font-size: 22px;
      font-weight: 500;
      color: var(--cream);
      flex: 1;
    }

    .search-box {
      display: flex;
      align-items: center;
      gap: 10px;
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 10px;
      padding: 8px 14px;
      width: 260px;
      transition: border-color .2s, box-shadow .2s;
    }

    .search-box:focus-within {
      border-color: var(--caramel);
      box-shadow: 0 0 0 3px rgba(139, 94, 60, .12);
    }

    .search-box span {
      font-size: 14px;
      color: var(--text-dim);
    }

    .search-input {
      background: none;
      border: none;
      outline: none;
      font-family: 'DM Sans', sans-serif;
      font-size: 13.5px;
      color: var(--text);
      width: 100%;
    }

    .search-input::placeholder {
      color: var(--text-mute);
    }

    .topbar-actions {
      display: flex;
      gap: 8px;
      align-items: center;
    }

    .btn-icon {
      width: 38px;
      height: 38px;
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 16px;
      cursor: pointer;
      transition: all .18s;
      position: relative;
    }

    .btn-icon:hover {
      background: var(--card2);
      border-color: var(--caramel);
    }

    .notif-dot {
      position: absolute;
      top: 6px;
      right: 6px;
      width: 7px;
      height: 7px;
      background: var(--red);
      border-radius: 50%;
      border: 1.5px solid var(--bg);
    }

    .hamburger-top {
      display: none;
      flex-direction: column;
      gap: 4px;
      width: 38px;
      height: 38px;
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 10px;
      cursor: pointer;
      align-items: center;
      justify-content: center;
      transition: background .2s;
    }

    .hamburger-top span {
      display: block;
      width: 16px;
      height: 1.5px;
      background: var(--text);
      border-radius: 2px;
    }

    /* ══ CONTENT ══ */
    .content {
      padding: 28px 32px 60px;
      flex: 1;
    }

    .view {
      display: none;
    }

    .view.active {
      display: block;
      animation: fadein .3s ease;
    }

    @keyframes fadein {
      from {
        opacity: 0;
        transform: translateY(10px);
      }

      to {
        opacity: 1;
        transform: none;
      }
    }

    /* ══ STAT CARDS ══ */
    .stats-grid {
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      gap: 16px;
      margin-bottom: 28px;
    }

    .stat-card {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 18px;
      padding: 22px 24px;
      position: relative;
      overflow: hidden;
      transition: border-color .2s, transform .2s;
    }

    .stat-card:hover {
      border-color: var(--caramel);
      transform: translateY(-2px);
    }

    .stat-card::before {
      content: '';
      position: absolute;
      top: -40px;
      right: -40px;
      width: 100px;
      height: 100px;
      border-radius: 50%;
      opacity: .04;
    }

    .stat-card.c-green::before {
      background: var(--green);
    }

    .stat-card.c-yellow::before {
      background: var(--yellow);
    }

    .stat-card.c-red::before {
      background: var(--red);
    }

    .stat-card.c-blue::before {
      background: var(--blue);
    }

    .stat-icon {
      width: 40px;
      height: 40px;
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 18px;
      margin-bottom: 14px;
    }

    .c-green .stat-icon {
      background: var(--green-bg);
    }

    .c-yellow .stat-icon {
      background: var(--yellow-bg);
    }

    .c-red .stat-icon {
      background: var(--red-bg);
    }

    .c-blue .stat-icon {
      background: var(--blue-bg);
    }

    .stat-val {
      font-family: 'Cormorant Garamond', serif;
      font-size: 34px;
      font-weight: 600;
      color: var(--cream);
      line-height: 1;
      margin-bottom: 4px;
    }

    .stat-label {
      font-size: 12px;
      color: var(--text-dim);
      font-weight: 300;
      letter-spacing: .03em;
    }

    .stat-delta {
      position: absolute;
      top: 20px;
      right: 20px;
      font-size: 11px;
      font-weight: 600;
      padding: 3px 8px;
      border-radius: 50px;
      font-family: 'DM Mono', monospace;
    }

    .stat-delta.up {
      background: var(--green-bg);
      color: var(--green);
    }

    .stat-delta.down {
      background: var(--red-bg);
      color: var(--red);
    }

    .stat-delta.warn {
      background: var(--yellow-bg);
      color: var(--yellow);
    }

    /* ══ CHARTS ══ */
    .charts-row {
      display: grid;
      grid-template-columns: 1fr 340px;
      gap: 16px;
      margin-bottom: 28px;
    }

    .chart-card {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 18px;
      padding: 24px;
    }

    .chart-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin-bottom: 20px;
    }

    .chart-title {
      font-family: 'Cormorant Garamond', serif;
      font-size: 18px;
      font-weight: 500;
      color: var(--cream);
    }

    .chart-sub {
      font-size: 12px;
      color: var(--text-dim);
      margin-top: 2px;
    }

    .chart-legend {
      display: flex;
      gap: 14px;
      flex-wrap: wrap;
    }

    .legend-item {
      display: flex;
      align-items: center;
      gap: 6px;
      font-size: 11.5px;
      color: var(--text-dim);
    }

    .legend-dot {
      width: 8px;
      height: 8px;
      border-radius: 50%;
    }

    .bar-chart {
      display: flex;
      align-items: flex-end;
      gap: 8px;
      height: 160px;
      padding-bottom: 28px;
      position: relative;
    }

    .bar-chart::after {
      content: '';
      position: absolute;
      bottom: 28px;
      left: 0;
      right: 0;
      height: 1px;
      background: var(--border);
    }

    .bar-group {
      flex: 1;
      display: flex;
      gap: 3px;
      align-items: flex-end;
      position: relative;
    }

    .bar {
      flex: 1;
      border-radius: 5px 5px 0 0;
      transition: opacity .2s;
      min-height: 4px;
      cursor: pointer;
    }

    .bar:hover {
      opacity: .75;
    }

    .bar.stock {
      background: linear-gradient(to top, var(--mahogany), var(--latte));
    }

    .bar.usage {
      background: linear-gradient(to top, rgba(196, 149, 106, .15), rgba(196, 149, 106, .35));
    }

    .bar-label {
      position: absolute;
      bottom: -22px;
      left: 50%;
      transform: translateX(-50%);
      font-size: 10px;
      color: var(--text-dim);
      white-space: nowrap;
      font-family: 'DM Mono', monospace;
    }

    .donut-wrap {
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 20px;
    }

    .donut-container {
      position: relative;
      width: 150px;
      height: 150px;
    }

    .donut-svg {
      transform: rotate(-90deg);
    }

    .donut-center {
      position: absolute;
      inset: 0;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
    }

    .donut-val {
      font-family: 'Cormorant Garamond', serif;
      font-size: 28px;
      font-weight: 600;
      color: var(--cream);
      line-height: 1;
    }

    .donut-sub {
      font-size: 10px;
      color: var(--text-dim);
      margin-top: 2px;
    }

    .donut-legend {
      width: 100%;
      display: flex;
      flex-direction: column;
      gap: 10px;
    }

    .donut-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      font-size: 12.5px;
    }

    .donut-row-left {
      display: flex;
      align-items: center;
      gap: 8px;
      color: var(--text);
    }

    .donut-row-val {
      font-family: 'DM Mono', monospace;
      font-size: 12px;
      color: var(--text-dim);
    }

    /* ══ TABLE ══ */
    .table-card {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 18px;
      overflow: hidden;
    }

    .table-toolbar {
      padding: 20px 24px;
      display: flex;
      align-items: center;
      gap: 12px;
      border-bottom: 1px solid var(--border);
      flex-wrap: wrap;
    }

    .table-toolbar-title {
      font-family: 'Cormorant Garamond', serif;
      font-size: 20px;
      font-weight: 500;
      color: var(--cream);
      flex: 1;
    }

    .filter-tabs {
      display: flex;
      gap: 4px;
      background: var(--surface);
      padding: 4px;
      border-radius: 10px;
    }

    .filter-tab {
      padding: 7px 16px;
      border-radius: 7px;
      font-size: 12.5px;
      font-weight: 500;
      cursor: pointer;
      border: none;
      background: none;
      color: var(--text-dim);
      transition: all .18s;
      font-family: 'DM Sans', sans-serif;
    }

    .filter-tab:hover {
      color: var(--text);
    }

    .filter-tab.active {
      background: var(--card2);
      color: var(--latte);
      border: 1px solid var(--border);
    }

    .btn-add {
      display: flex;
      align-items: center;
      gap: 7px;
      padding: 9px 18px;
      background: var(--caramel);
      color: var(--bg);
      border: none;
      border-radius: 10px;
      font-family: 'DM Sans', sans-serif;
      font-size: 13px;
      font-weight: 600;
      cursor: pointer;
      transition: all .2s;
      white-space: nowrap;
    }

    .btn-add:hover {
      background: var(--latte);
      transform: translateY(-1px);
    }

    .table-wrap {
      overflow-x: auto;
    }

    table {
      width: 100%;
      border-collapse: collapse;
    }

    thead th {
      padding: 12px 20px;
      text-align: left;
      font-size: 10.5px;
      font-weight: 600;
      letter-spacing: .14em;
      text-transform: uppercase;
      color: var(--text-dim);
      background: var(--surface);
      border-bottom: 1px solid var(--border);
      cursor: pointer;
      white-space: nowrap;
    }

    thead th:hover {
      color: var(--text);
    }

    tbody tr {
      transition: background .15s;
      cursor: pointer;
    }

    tbody tr:hover td {
      background: rgba(196, 149, 106, .04);
    }

    tbody td {
      padding: 14px 20px;
      border-bottom: 1px solid rgba(139, 94, 60, .06);
      font-size: 13.5px;
      color: var(--text);
      white-space: nowrap;
      vertical-align: middle;
    }

    .td-name {
      font-weight: 500;
      color: var(--cream);
    }

    .td-id {
      font-family: 'DM Mono', monospace;
      font-size: 11px;
      color: var(--text-mute);
    }

    .td-unit {
      font-size: 11px;
      color: var(--text-dim);
      margin-top: 1px;
    }

    .stock-bar-wrap {
      width: 90px;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }

    .stock-bar-bg {
      height: 5px;
      background: var(--surface);
      border-radius: 3px;
      overflow: hidden;
    }

    .stock-bar-fill {
      height: 100%;
      border-radius: 3px;
      transition: width .4s ease;
    }

    .stock-qty {
      font-family: 'DM Mono', monospace;
      font-size: 11.5px;
    }

    .badge {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 4px 10px;
      border-radius: 50px;
      font-size: 11px;
      font-weight: 600;
      white-space: nowrap;
    }

    .badge-green {
      background: var(--green-bg);
      color: var(--green);
      border: 1px solid rgba(74, 222, 128, .15);
    }

    .badge-yellow {
      background: var(--yellow-bg);
      color: var(--yellow);
      border: 1px solid rgba(252, 211, 77, .15);
    }

    .badge-red {
      background: var(--red-bg);
      color: var(--red);
      border: 1px solid rgba(248, 113, 113, .15);
    }

    .badge-blue {
      background: var(--blue-bg);
      color: var(--blue);
      border: 1px solid rgba(125, 211, 252, .15);
    }

    .badge-dim {
      background: rgba(255, 255, 255, .04);
      color: var(--text-dim);
      border: 1px solid var(--border);
    }

    .badge-latte {
      background: rgba(196, 149, 106, .12);
      color: var(--latte);
      border: 1px solid rgba(196, 149, 106, .2);
    }

    .badge-purple {
      background: rgba(192, 132, 252, .12);
      color: #c084fc;
      border: 1px solid rgba(192, 132, 252, .25);
    }

    .td-actions {
      display: flex;
      gap: 6px;
      justify-content: flex-end;
    }

    .act-btn {
      width: 30px;
      height: 30px;
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 8px;
      font-size: 13px;
      cursor: pointer;
      display: flex;
      align-items: center;
      justify-content: center;
      transition: all .15s;
      color: var(--text-dim);
    }

    .act-btn:hover {
      background: var(--card2);
      border-color: var(--caramel);
      color: var(--latte);
    }

    .act-btn.del:hover {
      border-color: var(--red);
      color: var(--red);
      background: var(--red-bg);
    }

    .table-footer {
      padding: 14px 24px;
      border-top: 1px solid var(--border);
      display: flex;
      align-items: center;
      justify-content: space-between;
      font-size: 12.5px;
      color: var(--text-dim);
    }

    .pagination {
      display: flex;
      gap: 4px;
    }

    .page-btn {
      width: 30px;
      height: 30px;
      background: none;
      border: 1px solid var(--border);
      border-radius: 7px;
      font-size: 12px;
      cursor: pointer;
      color: var(--text-dim);
      transition: all .15s;
      font-family: 'DM Sans', sans-serif;
    }

    .page-btn:hover {
      background: var(--card2);
      color: var(--text);
    }

    .page-btn.active {
      background: var(--caramel);
      color: var(--bg);
      border-color: var(--caramel);
      font-weight: 600;
    }

    /* ══ MODAL ══ */
    .modal-backdrop {
      position: fixed;
      inset: 0;
      background: rgba(0, 0, 0, .7);
      backdrop-filter: blur(10px);
      z-index: 3000;
      display: flex;
      align-items: center;
      justify-content: center;
      opacity: 0;
      pointer-events: none;
      transition: opacity .25s;
      padding: 16px;
    }

    .modal-backdrop.open {
      opacity: 1;
      pointer-events: all;
    }

    .modal {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 22px;
      width: min(540px, 100%);
      max-height: 90vh;
      overflow-y: auto;
      transform: scale(.94) translateY(16px);
      transition: transform .28s cubic-bezier(0.34, 1.2, 0.64, 1);
      box-shadow: 0 40px 100px rgba(0, 0, 0, .6);
    }

    .modal-backdrop.open .modal {
      transform: scale(1) translateY(0);
    }

    .modal-head {
      padding: 28px 28px 0;
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
    }

    .modal-title {
      font-family: 'Cormorant Garamond', serif;
      font-size: 26px;
      font-weight: 500;
      color: var(--cream);
    }

    .modal-sub {
      font-size: 13px;
      color: var(--text-dim);
      margin-top: 4px;
    }

    .modal-close {
      width: 34px;
      height: 34px;
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 9px;
      font-size: 16px;
      cursor: pointer;
      color: var(--text-dim);
      display: flex;
      align-items: center;
      justify-content: center;
      transition: all .15s;
      flex-shrink: 0;
    }

    .modal-close:hover {
      background: var(--red-bg);
      border-color: var(--red);
      color: var(--red);
    }

    .modal-body {
      padding: 24px 28px 28px;
    }

    .form-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 16px;
    }

    .form-grid.single {
      grid-template-columns: 1fr;
    }

    .form-grid.triple {
      grid-template-columns: 1fr 1fr 1fr;
    }

    .fgroup {
      display: flex;
      flex-direction: column;
      gap: 7px;
    }

    .fgroup.span2 {
      grid-column: span 2;
    }

    .flabel {
      font-size: 11px;
      font-weight: 600;
      letter-spacing: .1em;
      text-transform: uppercase;
      color: var(--text-dim);
    }

    .finput,
    .fselect,
    .ftextarea {
      padding: 11px 14px;
      background: var(--surface);
      border: 1.5px solid var(--border);
      border-radius: 10px;
      font-family: 'DM Sans', sans-serif;
      font-size: 13.5px;
      color: var(--text);
      outline: none;
      transition: border-color .2s, box-shadow .2s;
      appearance: none;
      -webkit-appearance: none;
    }

    .finput:focus,
    .fselect:focus,
    .ftextarea:focus {
      border-color: var(--caramel);
      box-shadow: 0 0 0 3px rgba(139, 94, 60, .12);
    }

    .finput::placeholder,
    .ftextarea::placeholder {
      color: var(--text-mute);
    }

    .fselect {
      cursor: pointer;
    }

    .fselect option {
      background: var(--card);
    }

    .ftextarea {
      resize: vertical;
      min-height: 80px;
    }

    .modal-footer {
      padding: 0 28px 28px;
      display: flex;
      gap: 10px;
      justify-content: flex-end;
    }

    .btn-cancel {
      padding: 10px 22px;
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 10px;
      font-family: 'DM Sans', sans-serif;
      font-size: 13.5px;
      font-weight: 500;
      color: var(--text-dim);
      cursor: pointer;
      transition: all .18s;
    }

    .btn-cancel:hover {
      background: var(--card2);
      color: var(--text);
    }

    .btn-save {
      padding: 10px 26px;
      background: var(--caramel);
      border: none;
      border-radius: 10px;
      font-family: 'DM Sans', sans-serif;
      font-size: 13.5px;
      font-weight: 600;
      color: var(--bg);
      cursor: pointer;
      transition: all .2s;
    }

    .btn-save:hover {
      background: var(--latte);
      transform: translateY(-1px);
    }

    /* ══ ALERTS ══ */
    .alerts-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-bottom: 28px;
    }

    .alert-item {
      display: flex;
      align-items: center;
      gap: 14px;
      padding: 14px 20px;
      border-radius: 14px;
      border: 1px solid;
      transition: transform .15s;
    }

    .alert-item:hover {
      transform: translateX(4px);
    }

    .alert-item.critical {
      background: var(--red-bg);
      border-color: rgba(248, 113, 113, .2);
    }

    .alert-item.warning {
      background: var(--yellow-bg);
      border-color: rgba(252, 211, 77, .2);
    }

    .alert-icon {
      font-size: 22px;
      flex-shrink: 0;
    }

    .alert-body {
      flex: 1;
    }

    .alert-name {
      font-size: 14px;
      font-weight: 500;
      color: var(--cream);
    }

    .alert-msg {
      font-size: 12px;
      color: var(--text-dim);
      margin-top: 2px;
    }

    .alert-action {
      padding: 7px 16px;
      border-radius: 8px;
      font-size: 12px;
      font-weight: 600;
      cursor: pointer;
      border: none;
      font-family: 'DM Sans', sans-serif;
      transition: all .18s;
    }

    .alert-item.critical .alert-action {
      background: var(--red);
      color: white;
    }

    .alert-item.warning .alert-action {
      background: var(--yellow);
      color: var(--bg);
    }

    .alert-action:hover {
      opacity: .85;
      transform: translateY(-1px);
    }

    /* ══ REPORTS ══ */
    .reports-grid {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 16px;
      margin-bottom: 28px;
    }

    .report-card {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 18px;
      padding: 24px;
      cursor: pointer;
      transition: all .22s;
    }

    .report-card:hover {
      border-color: var(--caramel);
      transform: translateY(-3px);
      box-shadow: 0 12px 40px rgba(0, 0, 0, .3);
    }

    .report-icon {
      font-size: 32px;
      margin-bottom: 14px;
    }

    .report-name {
      font-family: 'Cormorant Garamond', serif;
      font-size: 20px;
      font-weight: 500;
      color: var(--cream);
      margin-bottom: 6px;
    }

    .report-desc {
      font-size: 12.5px;
      color: var(--text-dim);
      font-weight: 300;
      line-height: 1.6;
    }

    /* ══ SUPPLIERS ══ */
    .suppliers-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
      gap: 16px;
      margin-top: 24px;
    }

    .supplier-card {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 18px;
      padding: 24px;
      transition: all .22s;
    }

    .supplier-card:hover {
      border-color: var(--caramel);
      transform: translateY(-2px);
    }

    .supplier-top {
      display: flex;
      align-items: center;
      gap: 12px;
      margin-bottom: 16px;
    }

    .supplier-avatar {
      width: 44px;
      height: 44px;
      border-radius: 12px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 20px;
      background: rgba(139, 94, 60, .12);
      border: 1px solid var(--border);
    }

    .supplier-name {
      font-size: 15px;
      font-weight: 600;
      color: var(--cream);
    }

    .supplier-type {
      font-size: 11.5px;
      color: var(--text-dim);
      margin-top: 2px;
    }

    .supplier-row {
      display: flex;
      justify-content: space-between;
      font-size: 12.5px;
      color: var(--text-dim);
      padding: 5px 0;
      border-bottom: 1px solid rgba(255, 255, 255, .04);
    }

    .supplier-row:last-child {
      border-bottom: none;
    }

    .supplier-row strong {
      color: var(--text);
    }

    /* ══ TOAST ══ */
    .toast-wrap {
      position: fixed;
      bottom: 28px;
      right: 28px;
      z-index: 9000;
      display: flex;
      flex-direction: column;
      gap: 8px;
      pointer-events: none;
    }

    .toast {
      background: var(--card2);
      border: 1px solid var(--border);
      color: var(--text);
      padding: 13px 20px;
      border-radius: 12px;
      font-size: 13.5px;
      font-weight: 500;
      display: flex;
      align-items: center;
      gap: 10px;
      box-shadow: 0 8px 30px rgba(0, 0, 0, .5);
      transform: translateX(80px);
      opacity: 0;
      transition: all .35s cubic-bezier(0.34, 1.3, 0.64, 1);
      pointer-events: all;
      border-left: 3px solid var(--latte);
      max-width: 320px;
    }

    .toast.show {
      transform: translateX(0);
      opacity: 1;
    }

    .toast.t-green {
      border-left-color: var(--green);
    }

    .toast.t-red {
      border-left-color: var(--red);
    }

    .toast.t-yellow {
      border-left-color: var(--yellow);
    }

    /* ══ EMPTY STATE ══ */
    .empty-state {
      text-align: center;
      padding: 60px 24px;
      color: var(--text-dim);
    }

    .empty-state div {
      font-size: 48px;
      margin-bottom: 12px;
    }

    .empty-state p {
      font-size: 14px;
      font-weight: 300;
    }

    /* ══ SIDEBAR OVERLAY ══ */
    .sidebar-overlay {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(0, 0, 0, .6);
      z-index: 190;
      backdrop-filter: blur(2px);
    }

    /* ══ ORDERS / RES / MSG STYLES ══ */
    .data-section {
      margin-bottom: 20px;
    }

    .section-head {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin-bottom: 16px;
    }

    .section-title-sm {
      font-family: 'Cormorant Garamond', serif;
      font-size: 18px;
      color: var(--cream);
    }

    .status-select {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 8px;
      color: var(--text);
      font-family: 'DM Sans', sans-serif;
      font-size: 12px;
      padding: 5px 8px;
      outline: none;
      cursor: pointer;
    }

    .status-select:focus {
      border-color: var(--caramel);
    }

    .msg-preview {
      max-width: 260px;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
      color: var(--text-dim);
      font-size: 12.5px;
    }

    .menu-img-thumb {
      width: 44px;
      height: 44px;
      border-radius: 8px;
      object-fit: cover;
      flex-shrink: 0;
    }

    .toggle-switch {
      width: 40px;
      height: 22px;
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 50px;
      cursor: pointer;
      position: relative;
      transition: background .2s;
      flex-shrink: 0;
    }

    .toggle-switch.on {
      background: var(--caramel);
      border-color: var(--caramel);
    }

    .toggle-knob {
      position: absolute;
      top: 2px;
      left: 2px;
      width: 16px;
      height: 16px;
      background: var(--text-dim);
      border-radius: 50%;
      transition: all .2s;
    }

    .toggle-switch.on .toggle-knob {
      left: 20px;
      background: var(--bg);
    }

    .orders-summary {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 18px;
      padding: 20px 24px;
      margin-bottom: 20px;
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      gap: 16px;
    }

    .os-item {
      text-align: center;
    }

    .os-val {
      font-family: 'Cormorant Garamond', serif;
      font-size: 2rem;
      color: var(--cream);
      display: block;
    }

    .os-label {
      font-size: 11px;
      color: var(--text-dim);
      letter-spacing: .1em;
      text-transform: uppercase;
    }

    /* ══ RESPONSIVE ══ */
    @media(max-width:1200px) {
      .stats-grid {
        grid-template-columns: repeat(2, 1fr);
      }

      .charts-row {
        grid-template-columns: 1fr;
      }

      .reports-grid {
        grid-template-columns: 1fr 1fr;
      }

      .orders-summary {
        grid-template-columns: 1fr 1fr;
      }
    }

    @media(max-width:960px) {
      .sidebar {
        transform: translateX(-100%);
      }

      .sidebar.open {
        transform: translateX(0);
        box-shadow: 8px 0 40px rgba(0, 0, 0, .5);
      }

      .sidebar-overlay {
        display: block;
        opacity: 0;
        pointer-events: none;
        transition: opacity .3s;
      }

      .sidebar-overlay.open {
        opacity: 1;
        pointer-events: all;
      }

      .main {
        margin-left: 0;
      }

      .hamburger-top {
        display: flex;
      }

      .content {
        padding: 20px 16px 60px;
      }

      .topbar {
        padding: 0 16px;
      }

      .search-box {
        width: 180px;
      }

      .form-grid {
        grid-template-columns: 1fr;
      }

      .fgroup.span2 {
        grid-column: span 1;
      }

      .form-grid.triple {
        grid-template-columns: 1fr 1fr;
      }
    }

    @media(max-width:640px) {
      .stats-grid {
        grid-template-columns: 1fr 1fr;
        gap: 10px;
      }

      .stat-val {
        font-size: 26px;
      }

      .stat-card {
        padding: 16px 18px;
      }

      .search-box {
        display: none;
      }

      .table-toolbar {
        gap: 8px;
      }

      .filter-tabs {
        display: none;
      }

      .reports-grid {
        grid-template-columns: 1fr;
      }

      .bar-chart {
        height: 120px;
      }

      .topbar-title {
        font-size: 18px;
      }

      .modal {
        border-radius: 16px;
      }

      .modal-head,
      .modal-body,
      .modal-footer {
        padding-left: 20px;
        padding-right: 20px;
      }

      .form-grid.triple {
        grid-template-columns: 1fr;
      }

      .toast-wrap {
        bottom: 20px;
        right: 12px;
        left: 12px;
      }

      .toast {
        max-width: 100%;
      }

      .orders-summary {
        grid-template-columns: 1fr 1fr;
      }
    }

    @media(max-width:400px) {
      .stats-grid {
        grid-template-columns: 1fr;
      }

      .suppliers-grid {
        grid-template-columns: 1fr;
      }

      .topbar {
        height: 56px;
      }
    }

    ::-webkit-scrollbar {
      width: 5px;
      height: 5px;
    }

    ::-webkit-scrollbar-track {
      background: var(--bg);
    }

    ::-webkit-scrollbar-thumb {
      background: var(--text-mute);
      border-radius: 3px;
    }

    ::-webkit-scrollbar-thumb:hover {
      background: var(--caramel);
    }
  </style>
</head>

<body>

  <div class="sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

  <!-- ══ SIDEBAR ══ -->
  <aside class="sidebar" id="sidebar">
    <div class="sidebar-logo">
      <div class="logo-main"><span class="logo-bean">☕</span> Cafe & Sync </div>
      <div class="logo-sub"> Cafe & Sync Admin</div>
    </div>
    <nav class="sidebar-nav">
      <div class="nav-group-label">Overview</div>
      <button class="nav-btn active" onclick="showView('dashboard',this)">
        <span class="ni">📊</span> Dashboard
      </button>

      <div class="nav-group-label">Cafe & Sync Store</div>
      <button class="nav-btn" onclick="showView('orders',this)">
        <span class="ni">🛒</span> Orders
        <?php if ($pendingOrders > 0): ?><span class="nav-badge"><?= $pendingOrders ?></span><?php endif; ?>
      </button>
      <button class="nav-btn" onclick="showView('reservations',this)">
        <span class="ni">📅</span> Reservations
        <?php if ($upcomingRes > 0): ?><span class="nav-badge warn"><?= $upcomingRes ?></span><?php endif; ?>
      </button>
      <button class="nav-btn" onclick="showView('messages',this)">
        <span class="ni">✉️</span> Messages
        <?php if ($unreadMsgs > 0): ?><span class="nav-badge blue"><?= $unreadMsgs ?></span><?php endif; ?>
      </button>
      <button class="nav-btn" onclick="showView('menu-mgmt',this)">
        <span class="ni">🍽️</span> Menu Items
        <span class="nav-badge green"><?= count($menuItems) ?></span>
      </button>

      <div class="nav-group-label">Inventory</div>
      <button class="nav-btn" onclick="showView('inventory',this)">
        <span class="ni">📦</span> Inventory
        <span class="nav-badge warn" id="sideAlertBadge">3</span>
      </button>
      <button class="nav-btn" onclick="showView('alerts',this)">
        <span class="ni">🔔</span> Alerts
        <span class="nav-badge" id="sideAlertCount">2</span>
      </button>

      <div class="nav-group-label">Manage</div>
      <button class="nav-btn" onclick="showView('suppliers',this)">
        <span class="ni">🚚</span> Suppliers
      </button>
      <button class="nav-btn" onclick="showView('reports',this)">
        <span class="ni">📈</span> Reports
      </button>
      <button class="nav-btn" onclick="showView('settings',this)">
        <span class="ni">⚙️</span> Settings
      </button>
    </nav>
    <div class="sidebar-footer">
      <div class="user-chip">
        <div class="user-avatar">👨‍💼</div>
        <div>
          <div class="user-name">Admin</div>
          <div class="user-role">Store Manager</div>
        </div>
      </div>
      <div class="sidebar-footer-links" style="margin-top:.8rem;padding:0 4px;display:flex;gap:.8rem;">
        <a href="index.php" target="_blank" class="sf-link"
          style="font-size:11px;color:var(--text-dim);text-decoration:none;">🌐 View Site</a>
        <a href="admin.php?logout=1" class="sf-link" style="font-size:11px;color:var(--red);text-decoration:none;">↩
          Logout</a>
      </div>
    </div>
  </aside>

  <!-- ══ MAIN ══ -->
  <div class="main">
    <header class="topbar">
      <button class="hamburger-top" onclick="openSidebar()"><span></span><span></span><span></span></button>
      <div class="topbar-title" id="topbarTitle">Dashboard</div>
      <div class="search-box">
        <span>🔍</span>
        <input class="search-input" id="searchInput" placeholder="Search inventory…" oninput="handleSearch()">
      </div>
      <div class="topbar-actions">
        <div class="btn-icon" onclick="showView('alerts',document.querySelectorAll('.nav-btn')[6])">🔔<div
            class="notif-dot" id="notifDot"></div>
        </div>
        <div class="btn-icon" onclick="showView('orders',document.querySelectorAll('.nav-btn')[1])" title="New Orders">
          🛒</div>
      </div>
    </header>

    <div class="content">

      <!-- ══ DASHBOARD VIEW ══ -->
      <div class="view active" id="view-dashboard">
        <!-- Store Stats Row -->
        <div
          style="margin-bottom:12px;font-size:11px;letter-spacing:.15em;text-transform:uppercase;color:var(--text-dim);">
          🛒 Store Overview</div>
        <div class="stats-grid" style="margin-bottom:16px">
          <div class="stat-card c-blue">
            <div class="stat-icon">🛒</div>
            <div class="stat-val"><?= $totalOrders ?></div>
            <div class="stat-label">Total Orders</div>
            <?php if ($pendingOrders > 0): ?>
              <div class="stat-delta warn"><?= $pendingOrders ?> pending</div><?php endif; ?>
          </div>
          <div class="stat-card c-green">
            <div class="stat-icon">💰</div>
            <div class="stat-val">₱<?= number_format($totalRevenue, 0) ?></div>
            <div class="stat-label">Total Revenue</div>
            <div class="stat-delta up">all time</div>
          </div>
          <div class="stat-card c-yellow">
            <div class="stat-icon">📅</div>
            <div class="stat-val"><?= $upcomingRes ?></div>
            <div class="stat-label">Upcoming Reservations</div>
          </div>
          <div class="stat-card c-red">
            <div class="stat-icon">✉️</div>
            <div class="stat-val"><?= $unreadMsgs ?></div>
            <div class="stat-label">Unread Messages</div>
            <?php if ($unreadMsgs > 0): ?>
              <div class="stat-delta down">new</div><?php endif; ?>
          </div>
        </div>

        <!-- Inventory Stats Row -->
        <div
          style="margin-bottom:12px;font-size:11px;letter-spacing:.15em;text-transform:uppercase;color:var(--text-dim);">
          📦 Inventory Overview</div>
        <div class="stats-grid">
          <div class="stat-card c-blue">
            <div class="stat-icon">📦</div>
            <div class="stat-val" id="statTotal">—</div>
            <div class="stat-label">Total Items</div>
          </div>
          <div class="stat-card c-green">
            <div class="stat-icon">✅</div>
            <div class="stat-val" id="statInStock">—</div>
            <div class="stat-label">In Stock</div>
            <div class="stat-delta up" id="statInStockPct">—</div>
          </div>
          <div class="stat-card c-yellow">
            <div class="stat-icon">⚠️</div>
            <div class="stat-val" id="statLow">—</div>
            <div class="stat-label">Low Stock</div>
          </div>
          <div class="stat-card c-red">
            <div class="stat-icon">🚨</div>
            <div class="stat-val" id="statOut">—</div>
            <div class="stat-label">Out of Stock</div>
          </div>
        </div>

        <div class="charts-row">
          <div class="chart-card">
            <div class="chart-header">
              <div>
                <div class="chart-title">Inventory by Category</div>
                <div class="chart-sub">Stock level vs minimum threshold</div>
              </div>
              <div class="chart-legend">
                <div class="legend-item">
                  <div class="legend-dot" style="background:var(--latte)"></div>Current Stock
                </div>
                <div class="legend-item">
                  <div class="legend-dot" style="background:rgba(196,149,106,.35)"></div>Min Level
                </div>
              </div>
            </div>
            <div class="bar-chart" id="barChart"></div>
          </div>
          <div class="chart-card">
            <div class="chart-header">
              <div>
                <div class="chart-title">By Category</div>
                <div class="chart-sub">Item distribution</div>
              </div>
            </div>
            <div class="donut-wrap">
              <div class="donut-container">
                <svg class="donut-svg" width="150" height="150" viewBox="0 0 150 150">
                  <circle cx="75" cy="75" r="58" fill="none" stroke="var(--surface)" stroke-width="18" />
                  <circle id="donut1" cx="75" cy="75" r="58" fill="none" stroke="#C4956A" stroke-width="18"
                    stroke-dasharray="0 364" />
                  <circle id="donut2" cx="75" cy="75" r="58" fill="none" stroke="#8B5E3C" stroke-width="18"
                    stroke-dasharray="0 364" />
                  <circle id="donut3" cx="75" cy="75" r="58" fill="none" stroke="#5C3317" stroke-width="18"
                    stroke-dasharray="0 364" />
                  <circle id="donut4" cx="75" cy="75" r="58" fill="none" stroke="#4ADE80" stroke-width="18"
                    stroke-dasharray="0 364" />
                  <circle id="donut5" cx="75" cy="75" r="58" fill="none" stroke="#7DD3FC" stroke-width="18"
                    stroke-dasharray="0 364" />
                </svg>
                <div class="donut-center">
                  <div class="donut-val" id="donutTotal">—</div>
                  <div class="donut-sub">items</div>
                </div>
              </div>
              <div class="donut-legend" id="donutLegend"></div>
            </div>
          </div>
        </div>

        <div id="dashAlerts"></div>

        <!-- Recent Orders on Dashboard -->
        <div class="table-card">
          <div class="table-toolbar">
            <div class="table-toolbar-title">Recent Orders</div>
            <button class="btn-add" onclick="showView('orders',document.querySelectorAll('.nav-btn')[1])">View All
              →</button>
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Order #</th>
                  <th>Customer</th>
                  <th>Items</th>
                  <th>Total</th>
                  <th>Status</th>
                  <th>Date</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach (array_slice($orders, 0, 5) as $o): ?>
                  <tr onclick="showView('orders',document.querySelectorAll('.nav-btn')[1])">
                    <td><span class="td-id">#<?= str_pad($o['id'], 5, '0', STR_PAD_LEFT) ?></span></td>
                    <td>
                      <div class="td-name"><?= htmlspecialchars($o['customer_name']) ?></div>
                    </td>
                    <td>
                      <div class="msg-preview"><?= htmlspecialchars($o['items_list'] ?? '—') ?></div>
                    </td>
                    <td style="font-family:'DM Mono',monospace">₱<?= number_format($o['total_amount'], 2) ?></td>
                    <td><?php
                    $sc = ['pending' => 'badge-yellow', 'preparing' => 'badge-blue', 'ready' => 'badge-green', 'completed' => 'badge-green', 'cancelled' => 'badge-red'];
                    echo '<span class="badge ' . ($sc[$o['status']] ?? 'badge-dim') . '">' . ucfirst($o['status']) . '</span>';
                    ?></td>
                    <td style="color:var(--text-dim);font-size:12px"><?= date('M j, g:ia', strtotime($o['created_at'])) ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- ══ ORDERS VIEW ══ -->
      <div class="view" id="view-orders">
        <div style="margin-bottom:24px">
          <div
            style="font-size:11px;letter-spacing:.15em;text-transform:uppercase;color:var(--text-dim);margin-bottom:8px;">
            🛒 Order Management</div>
          <h2 style="font-family:'Cormorant Garamond',serif;font-size:32px;color:var(--cream);font-weight:300;">Customer
            <em style="font-style:italic;color:var(--latte)">Orders</em></h2>
        </div>
        <div class="orders-summary">
          <div class="os-item"><span class="os-val"><?= $totalOrders ?></span><span class="os-label">Total Orders</span>
          </div>
          <div class="os-item"><span class="os-val" style="color:var(--yellow)"><?= $pendingOrders ?></span><span
              class="os-label">Pending</span></div>
          <div class="os-item"><span class="os-val"
              style="color:var(--green)">₱<?= number_format($totalRevenue, 0) ?></span><span
              class="os-label">Revenue</span></div>
          <div class="os-item"><span
              class="os-val"><?= count(array_filter($orders, fn($o) => $o['status'] === 'completed')) ?></span><span
              class="os-label">Completed</span></div>
        </div>
        <div class="table-card">
          <div class="table-toolbar">
            <div class="table-toolbar-title">All Orders</div>
            <div class="filter-tabs">
              <button class="filter-tab active" onclick="filterOrderStatus('all',this)">All</button>
              <button class="filter-tab" onclick="filterOrderStatus('pending',this)">Pending</button>
              <button class="filter-tab" onclick="filterOrderStatus('accepted',this)">Accepted</button>
              <button class="filter-tab" onclick="filterOrderStatus('preparing',this)">Preparing</button>
              <button class="filter-tab" onclick="filterOrderStatus('for_delivery',this)">🛵 Delivering</button>
              <button class="filter-tab" onclick="filterOrderStatus('ready_pickup',this)">🏪 Ready</button>
              <button class="filter-tab" onclick="filterOrderStatus('completed',this)">Completed</button>
            </div>
          </div>
          <div class="table-wrap">
            <table id="ordersTable">
              <thead>
                <tr>
                  <th>Order #</th>
                  <th>Customer</th>
                  <th>Phone</th>
                  <th>Type</th>
                  <th>Items</th>
                  <th>Total</th>
                  <th>Status</th>
                  <th>Notes</th>
                  <th>Date</th>
                  <th>Update</th>
                  <th>Invoice</th>
                </tr>
              </thead>
              <tbody id="ordersTbody">
                <?php foreach ($orders as $o):
                  $sc = [
                    'pending'          => 'badge-yellow',
                    'accepted'         => 'badge-blue',
                    'preparing'        => 'badge-purple',
                    'for_delivery'     => 'badge-green',
                    'ready_pickup'     => 'badge-latte',
                    'completed'        => 'badge-green',
                    'cancelled'        => 'badge-red',
                    'refund_requested' => 'badge-yellow',
                    'refunded'         => 'badge-dim',
                  ];
                  ?>
                  <tr data-status="<?= $o['status'] ?>">
                    <td><span class="td-id">#<?= str_pad($o['id'], 5, '0', STR_PAD_LEFT) ?></span></td>
                    <td>
                      <div class="td-name"><?= htmlspecialchars($o['customer_name']) ?></div>
                      <div class="td-unit"><?= htmlspecialchars($o['customer_email'] ?? '') ?></div>
                    </td>
                    <td style="color:var(--text-dim);font-size:12.5px"><?= htmlspecialchars($o['customer_phone'] ?? '—') ?>
                    </td>
                    <td>
                      <?php if ($o['order_type'] === 'delivery'): ?>
                        <span style="display:inline-flex;flex-direction:column;align-items:flex-start;gap:2px;">
                          <span style="font-size:11px;font-weight:700;color:var(--green);background:rgba(74,222,128,.1);border:1px solid rgba(74,222,128,.2);padding:2px 7px;border-radius:50px;white-space:nowrap;">🛵 Delivery</span>
                          <?php if ($o['delivery_address']): ?>
                          <span style="font-size:10px;color:var(--text-dim);max-width:130px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= htmlspecialchars($o['delivery_address']) ?>">📍 <?= htmlspecialchars($o['delivery_address']) ?></span>
                          <?php endif; ?>
                        </span>
                      <?php else: ?>
                        <span style="font-size:11px;font-weight:700;color:var(--latte);background:rgba(196,149,106,.1);border:1px solid rgba(196,149,106,.2);padding:2px 7px;border-radius:50px;white-space:nowrap;">🏪 Pickup</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div class="msg-preview"><?= htmlspecialchars($o['items_list'] ?? '—') ?></div>
                    </td>
                    <td style="font-family:'DM Mono',monospace;font-weight:600">₱<?= number_format($o['total_amount'], 2) ?>
                    </td>
                    <td><span class="badge <?= $sc[$o['status']] ?? 'badge-dim' ?>"><?= ucfirst($o['status']) ?></span></td>
                    <td>
                      <div class="msg-preview"><?= htmlspecialchars($o['notes'] ?? '—') ?></div>
                    </td>
                    <td style="color:var(--text-dim);font-size:12px"><?= date('M j, g:ia', strtotime($o['created_at'])) ?>
                    </td>
                    <td onclick="event.stopPropagation()">
                      <select class="status-select" onchange="updateOrderStatus(<?= $o['id'] ?>,this.value,this)"
                              data-type="<?= $o['order_type'] ?>">
                        <?php
                        $isDelivOrder = $o['order_type'] === 'delivery';
                        $allStatuses = $isDelivOrder
                          ? ['pending','accepted','preparing','for_delivery','completed','cancelled','refund_requested','refunded']
                          : ['pending','accepted','preparing','ready_pickup','completed','cancelled','refund_requested','refunded'];
                        $terminalSt  = in_array($o['status'], ['completed','cancelled','refunded']);
                        foreach ($allStatuses as $s):
                          $disabled = $terminalSt && !in_array($s, ['completed','cancelled','refunded']);
                          $label = [
                            'pending'          => '⏳ Pending',
                            'accepted'         => '✅ Accepted',
                            'preparing'        => '👨‍🍳 Preparing',
                            'for_delivery'     => '🛵 Out for Delivery',
                            'ready_pickup'     => '🏪 Ready for Pickup',
                            'completed'        => '✔ Completed',
                            'cancelled'        => '✕ Cancelled',
                            'refund_requested' => '↩ Refund Requested',
                            'refunded'         => '💸 Refunded',
                          ][$s] ?? ucfirst($s);
                        ?>
                          <option value="<?= $s ?>"
                            <?= $o['status'] === $s ? 'selected' : '' ?>
                            <?= $disabled ? 'disabled' : '' ?>>
                            <?= $label ?></option>
                        <?php endforeach; ?>
                      </select>
                    </td>
                    <td onclick="event.stopPropagation()" style="text-align:center">
                      <?php if ($o['status'] === 'completed'): ?>
                        <div style="display:flex;flex-direction:column;gap:4px;align-items:center">
                          <a href="invoice.php?order_id=<?= $o['id'] ?>" target="_blank"
                            style="background:rgba(74,222,128,.1);color:var(--green);border:1px solid rgba(74,222,128,.25);border-radius:6px;padding:4px 9px;font-size:11px;font-weight:600;cursor:pointer;white-space:nowrap;text-decoration:none;transition:all .15s"
                            onmouseover="this.style.background='rgba(74,222,128,.22)'"
                            onmouseout="this.style.background='rgba(74,222,128,.1)'" title="Open printable invoice page">🖨
                            Print</a>
                        </div>
                      <?php else: ?>
                        <span style="color:var(--text-mute);font-size:11px">—</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="table-footer"><span><?= count($orders) ?> total orders</span></div>
        </div>
      </div>

      <!-- ══ RESERVATIONS VIEW ══ -->
      <div class="view" id="view-reservations">
        <div style="margin-bottom:24px">
          <div
            style="font-size:11px;letter-spacing:.15em;text-transform:uppercase;color:var(--text-dim);margin-bottom:8px;">
            📅 Table Management</div>
          <h2 style="font-family:'Cormorant Garamond',serif;font-size:32px;color:var(--cream);font-weight:300;">Table
            <em style="font-style:italic;color:var(--latte)">Reservations</em></h2>
        </div>
        <div class="table-card">
          <div class="table-toolbar">
            <div class="table-toolbar-title">All Reservations</div>
            <div class="filter-tabs">
              <button class="filter-tab active" onclick="filterResStatus('all',this)">All</button>
              <button class="filter-tab" onclick="filterResStatus('pending',this)">Pending</button>
              <button class="filter-tab" onclick="filterResStatus('confirmed',this)">Confirmed</button>
              <button class="filter-tab" onclick="filterResStatus('cancelled',this)">Cancelled</button>
            </div>
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Name</th>
                  <th>Contact</th>
                  <th>Date</th>
                  <th>Time</th>
                  <th>Party</th>
                  <th>Notes</th>
                  <th>Status</th>
                  <th>Booked</th>
                  <th>Update</th>
                </tr>
              </thead>
              <tbody id="resTbody">
                <?php foreach ($reservations as $r):
                  $sc = ['pending' => 'badge-yellow', 'confirmed' => 'badge-green', 'cancelled' => 'badge-red'];
                  $isPast = $r['reservation_date'] < date('Y-m-d');
                  $rId = (int) $r['id'];
                  // Detect duplicate: same email, same date, not cancelled, different ID
                  $isDuplicate = false;
                  if (!empty($r['customer_email']) && $r['status'] !== 'cancelled') {
                    foreach ($reservations as $other) {
                      if ((int) $other['id'] !== $rId && $other['customer_email'] === $r['customer_email'] && $other['reservation_date'] === $r['reservation_date'] && $other['status'] !== 'cancelled') {
                        $isDuplicate = true;
                        break;
                      }
                    }
                  }
                  // Detect time conflict: any other non-cancelled reservation within 30 min on same date
                  $hasConflict = false;
                  if ($r['status'] !== 'cancelled') {
                    $rTs = strtotime($r['reservation_date'] . ' ' . $r['reservation_time']);
                    foreach ($reservations as $other) {
                      if ((int) $other['id'] !== $rId && $other['reservation_date'] === $r['reservation_date'] && $other['status'] !== 'cancelled') {
                        $otherTs = strtotime($other['reservation_date'] . ' ' . $other['reservation_time']);
                        if (abs($rTs - $otherTs) < 1800) {
                          $hasConflict = true;
                          break;
                        }
                      }
                    }
                  }
                  ?>
                  <tr id="res-row-<?= $r['id'] ?>" data-status="<?= $r['status'] ?>"
                    style="<?= $isPast ? 'opacity:.6' : '' ?><?= $isDuplicate ? 'outline:1px solid rgba(248,113,113,0.4);' : '' ?>">
                    <td>
                      <div class="td-name"><?= htmlspecialchars($r['customer_name']) ?></div>
                      <?php if ($isDuplicate): ?><span class="badge badge-red"
                          title="Same email has multiple bookings on this date" style="margin-top:4px;font-size:10px">⚠
                          Duplicate</span><?php endif; ?>
                    </td>
                    <td>
                      <div style="font-size:12.5px"><?= htmlspecialchars($r['customer_email'] ?? '—') ?></div>
                      <div class="td-unit"><?= htmlspecialchars($r['customer_phone'] ?? '') ?></div>
                    </td>
                    <td style="font-family:'DM Mono',monospace;font-size:12.5px">
                      <?= date('M j, Y', strtotime($r['reservation_date'])) ?>  <?= $isPast ? ' <span style="color:var(--text-mute);font-size:10px">(past)</span>' : '' ?>
                    </td>
                    <td style="font-family:'DM Mono',monospace;font-size:12.5px">
                      <?= date('g:i A', strtotime($r['reservation_time'])) ?>
                      <?php if ($hasConflict): ?><br><span style="color:var(--yellow);font-size:10px"
                          title="Another reservation is within 30 minutes of this slot">⚡ Time conflict</span><?php endif; ?>
                    </td>
                    <td style="text-align:center"><?= $r['party_size'] ?> pax</td>
                    <td>
                      <div class="msg-preview"><?= htmlspecialchars($r['notes'] ?? '—') ?></div>
                    </td>
                    <td><span class="badge <?= $sc[$r['status']] ?? 'badge-dim' ?>"><?= ucfirst($r['status']) ?></span></td>
                    <td style="color:var(--text-dim);font-size:11px"><?= date('M j', strtotime($r['created_at'])) ?></td>
                    <td onclick="event.stopPropagation()">
                      <select class="status-select" onchange="updateResStatus(<?= $r['id'] ?>,this.value,this)">
                        <?php foreach (['pending', 'confirmed', 'cancelled'] as $s): ?>
                          <option value="<?= $s ?>" <?= $r['status'] === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="table-footer"><span><?= count($reservations) ?> total reservations · <?= $upcomingRes ?>
              upcoming</span></div>
        </div>
      </div>

      <!-- ══ MESSAGES VIEW ══ -->
      <div class="view" id="view-messages">
        <div style="margin-bottom:24px">
          <div
            style="font-size:11px;letter-spacing:.15em;text-transform:uppercase;color:var(--text-dim);margin-bottom:8px;">
            ✉️ Contact Inbox</div>
          <h2 style="font-family:'Cormorant Garamond',serif;font-size:32px;color:var(--cream);font-weight:300;">Customer
            <em style="font-style:italic;color:var(--latte)">Messages</em></h2>
        </div>
        <div class="table-card">
          <div class="table-toolbar">
            <div class="table-toolbar-title">Inbox <span style="font-size:13px;color:var(--text-dim)">(<?= $unreadMsgs ?>
                unread)</span></div>
            <div class="filter-tabs">
              <button class="filter-tab active" onclick="filterMsgRead('all',this)">All</button>
              <button class="filter-tab" onclick="filterMsgRead('unread',this)">Unread</button>
              <button class="filter-tab" onclick="filterMsgRead('read',this)">Read</button>
            </div>
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Status</th>
                  <th>From</th>
                  <th>Email</th>
                  <th>Subject</th>
                  <th>Message</th>
                  <th>Received</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody id="msgTbody">
                <?php foreach ($messages as $m): ?>
                  <tr data-read="<?= $m['is_read'] ?>" id="msg-row-<?= $m['id'] ?>"
                    style="<?= !$m['is_read'] ? 'background:rgba(125,211,252,.03)' : '' ?>">
                    <td>
                      <?php if (!$m['is_read']): ?>
                        <span class="badge badge-blue">New</span>
                      <?php else: ?>
                        <span style="color:var(--text-mute);font-size:12px">Read</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div class="td-name"><?= htmlspecialchars($m['name']) ?></div>
                    </td>
                    <td style="font-size:12.5px;color:var(--text-dim)"><?= htmlspecialchars($m['email']) ?></td>
                    <td><span class="badge badge-dim"><?= htmlspecialchars($m['subject'] ?? 'General') ?></span></td>
                    <td>
                      <div class="msg-preview" title="<?= htmlspecialchars($m['message']) ?>">
                        <?= htmlspecialchars($m['message']) ?></div>
                    </td>
                    <td style="color:var(--text-dim);font-size:12px"><?= date('M j, g:ia', strtotime($m['created_at'])) ?>
                    </td>
                    <td>
                      <div class="td-actions">
                        <?php if (!$m['is_read']): ?>
                          <div class="act-btn" onclick="markRead(<?= $m['id'] ?>)" title="Mark as read">✓</div>
                        <?php endif; ?>
                        <a href="mailto:<?= htmlspecialchars($m['email']) ?>" class="act-btn" title="Reply via email">↩</a>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="table-footer"><span><?= count($messages) ?> total messages</span></div>
        </div>
      </div>

      <!-- ══ MENU MANAGEMENT VIEW ══ -->
      <div class="view" id="view-menu-mgmt">
        <div style="margin-bottom:24px">
          <div
            style="font-size:11px;letter-spacing:.15em;text-transform:uppercase;color:var(--text-dim);margin-bottom:8px;">
            🍽️ Menu Management</div>
          <h2 style="font-family:'Cormorant Garamond',serif;font-size:32px;color:var(--cream);font-weight:300;">Menu <em
              style="font-style:italic;color:var(--latte)">Items</em></h2>
        </div>
        <div class="table-card">
          <div class="table-toolbar">
            <div class="table-toolbar-title">All Items</div>
            <div class="filter-tabs" id="menuCatTabs">
              <button class="filter-tab active" onclick="filterMenuCat('all',this)">All</button>
              <?php foreach ($categories as $c): ?>
                <button class="filter-tab" onclick="filterMenuCat('<?= $c['id'] ?>',this)"><?= $c['icon'] ?>
                  <?= $c['name'] ?></button>
              <?php endforeach; ?>
            </div>
            <button class="btn-add" onclick="openMenuModal()">+ Add Item</button>
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Image</th>
                  <th>Name</th>
                  <th>Category</th>
                  <th>Price</th>
                  <th>Featured</th>
                  <th>Available</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody id="menuMgmtTbody">
                <?php foreach ($menuItems as $item): ?>
                  <tr data-cat="<?= $item['category_id'] ?>" id="menu-row-<?= $item['id'] ?>">
                    <td><img src="<?= htmlspecialchars($item['image_url'] ?? '') ?>" class="menu-img-thumb"
                        onerror="this.src='https://via.placeholder.com/44x44/1E1A16/C4956A?text=☕'"></td>
                    <td>
                      <div class="td-name"><?= htmlspecialchars($item['name']) ?></div>
                      <div class="td-unit" style="max-width:200px;white-space:normal;line-height:1.4">
                        <?= htmlspecialchars(substr($item['description'], 0, 60)) ?>  <?= strlen($item['description']) > 60 ? '…' : '' ?>
                      </div>
                    </td>
                    <td><span class="badge badge-dim"><?= htmlspecialchars($item['cat_name']) ?></span></td>
                    <td style="font-family:'DM Mono',monospace;font-weight:600;color:var(--latte)">
                      ₱<?= number_format($item['price'] ?? 0, 2) ?></td>
                    <td>
                      <div class="toggle-switch <?= $item['is_featured'] ? 'on' : '' ?>" id="feat-<?= $item['id'] ?>"
                        onclick="toggleFeatured(<?= $item['id'] ?>,this)">
                        <div class="toggle-knob"></div>
                      </div>
                    </td>
                    <td>
                      <div class="toggle-switch <?= $item['is_available'] ? 'on' : '' ?>" id="avail-<?= $item['id'] ?>"
                        onclick="toggleAvailable(<?= $item['id'] ?>,this)">
                        <div class="toggle-knob"></div>
                      </div>
                    </td>
                    <td>
                      <div class="td-actions">
                        <div class="act-btn"
                          onclick="openMenuModal(<?= $item['id'] ?>,'<?= addslashes($item['name']) ?>','<?= $item['category_id'] ?>','<?= addslashes(substr($item['description'], 0, 200)) ?>',<?= $item['price'] ?? 0 ?>,'<?= addslashes($item['image_url'] ?? '') ?>',<?= $item['is_featured'] ?>,<?= $item['is_available'] ?>)"
                          title="Edit">✏️</div>
                        <div class="act-btn del"
                          onclick="deleteMenuItem(<?= $item['id'] ?>,'<?= addslashes($item['name']) ?>')" title="Delete">🗑
                        </div>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="table-footer"><span><?= count($menuItems) ?> menu items</span></div>
        </div>
      </div>

      <!-- ══ INVENTORY VIEW ══ -->
      <div class="view" id="view-inventory">
        <div class="table-card">
          <div class="table-toolbar">
            <div class="table-toolbar-title">Inventory Stock</div>
            <div class="filter-tabs">
              <button class="filter-tab active" onclick="filterCat('all',this)">All</button>
              <button class="filter-tab" onclick="filterCat('Beans & Coffee',this)">Beans</button>
              <button class="filter-tab" onclick="filterCat('Milk & Dairy',this)">Dairy</button>
              <button class="filter-tab" onclick="filterCat('Syrups & Flavorings',this)">Syrups</button>
              <button class="filter-tab" onclick="filterCat('Pastries',this)">Pastries</button>
              <button class="filter-tab" onclick="filterCat('Supplies',this)">Supplies</button>
            </div>
            <button class="btn-add" onclick="openAddModal()">+ Add Item</button>
            <button class="btn-add"
              style="background:var(--surface);color:var(--text-dim);border:1px solid var(--border)"
              onclick="exportCSV()">⬇ CSV</button>
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th onclick="sortTable('id')">ID</th>
                  <th onclick="sortTable('name')">Item</th>
                  <th onclick="sortTable('category')">Category</th>
                  <th onclick="sortTable('quantity')">Stock</th>
                  <th>Status</th>
                  <th onclick="sortTable('supplier')">Supplier</th>
                  <th onclick="sortTable('cost')">Unit Cost</th>
                  <th onclick="sortTable('expiry')">Expiry</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody id="inventoryTbody"></tbody>
            </table>
            <div class="empty-state" id="inventoryEmpty" style="display:none">
              <div>📦</div>
              <p>No items found</p>
            </div>
          </div>
          <div class="table-footer">
            <span id="tableFooterText">Loading…</span>
            <div class="pagination" id="pagination"></div>
          </div>
        </div>
      </div>

      <!-- ══ ALERTS VIEW ══ -->
      <div class="view" id="view-alerts">
        <div style="margin-bottom:24px">
          <div
            style="font-size:11px;letter-spacing:.15em;text-transform:uppercase;color:var(--text-dim);margin-bottom:8px;">
            🔔 Notifications</div>
          <h2 style="font-family:'Cormorant Garamond',serif;font-size:32px;color:var(--cream);font-weight:300;">Stock
            <em style="font-style:italic;color:var(--latte)">Alerts</em></h2>
        </div>
        <div class="alerts-list" id="alertsList"></div>
      </div>

      <!-- ══ SUPPLIERS VIEW ══ -->
      <div class="view" id="view-suppliers">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:24px">
          <div>
            <div
              style="font-size:11px;letter-spacing:.15em;text-transform:uppercase;color:var(--text-dim);margin-bottom:8px;">
              🚚 Vendors</div>
            <h2 style="font-family:'Cormorant Garamond',serif;font-size:32px;color:var(--cream);font-weight:300;">Our
              <em style="font-style:italic;color:var(--latte)">Suppliers</em></h2>
          </div>
          <button class="btn-add" onclick="openSupplierModal()">+ Add Supplier</button>
        </div>
        <div class="suppliers-grid" id="suppliersGrid"></div>
      </div>

      <!-- ══ REPORTS VIEW ══ -->
      <div class="view" id="view-reports">
        <div style="margin-bottom:24px">
          <div
            style="font-size:11px;letter-spacing:.15em;text-transform:uppercase;color:var(--text-dim);margin-bottom:8px;">
            📈 Analytics</div>
          <h2 style="font-family:'Cormorant Garamond',serif;font-size:32px;color:var(--cream);font-weight:300;">
            Inventory <em style="font-style:italic;color:var(--latte)">Reports</em></h2>
        </div>
        <div class="reports-grid">
          <div class="report-card" onclick="exportCSV()">
            <div class="report-icon">⬇️</div>
            <div class="report-name">Export Inventory CSV</div>
            <div class="report-desc">Download full inventory data as CSV for spreadsheet analysis.</div>
          </div>
        </div>
      </div>

      <!-- ══ SETTINGS VIEW ══ -->
      <div class="view" id="view-settings">
        <div style="margin-bottom:28px">
          <div
            style="font-size:11px;letter-spacing:.15em;text-transform:uppercase;color:var(--text-dim);margin-bottom:8px;">
            ⚙️ Configuration</div>
          <h2 style="font-family:'Cormorant Garamond',serif;font-size:32px;color:var(--cream);font-weight:300;">System
            <em style="font-style:italic;color:var(--latte)">Settings</em></h2>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;max-width:720px;">
          <div class="chart-card">
            <div class="chart-title" style="margin-bottom:16px">Alert Thresholds</div>
            <div class="fgroup" style="margin-bottom:12px"><label class="flabel">Low Stock Warning (%)</label><input
                class="finput" type="number" value="25" min="5" max="50"></div>
            <div class="fgroup" style="margin-bottom:12px"><label class="flabel">Critical Stock (%)</label><input
                class="finput" type="number" value="10" min="1" max="25"></div>
            <div class="fgroup"><label class="flabel">Expiry Warning (days)</label><input class="finput" type="number"
                value="7" min="1" max="30"></div>
          </div>
          <div class="chart-card">
            <div class="chart-title" style="margin-bottom:16px">Site Config</div>
            <div class="fgroup" style="margin-bottom:12px"><label class="flabel">Site Name</label><input class="finput"
                value="Cafe &amp; Sync"></div>
            <div class="fgroup" style="margin-bottom:12px"><label class="flabel">Admin Password</label><input
                class="finput" type="password" placeholder="••••••••"></div>
            <div class="fgroup"><label class="flabel">Currency Symbol</label><input class="finput" value="₱"></div>
          </div>
        </div>
        <div style="margin-top:16px"><button class="btn-save"
            onclick="showToast('✅ Settings saved successfully','success')">Save Settings</button></div>
      </div>

    </div><!-- /content -->
  </div><!-- /main -->

  <!-- ══ INVENTORY ADD/EDIT MODAL ══ -->
  <div class="modal-backdrop" id="itemModal">
    <div class="modal">
      <div class="modal-head">
        <div>
          <div class="modal-title" id="modalTitle">Add New Item</div>
          <div class="modal-sub" id="modalSub">Fill in inventory details below</div>
        </div>
        <button class="modal-close" onclick="closeModal('itemModal')">✕</button>
      </div>
      <div class="modal-body">
        <div class="form-grid" style="margin-bottom:14px">
          <div class="fgroup"><label class="flabel">Item Name *</label><input class="finput" id="f-name"
              placeholder="e.g. Ethiopian Yirgacheffe"></div>
          <div class="fgroup"><label class="flabel">Category *</label>
            <select class="fselect" id="f-category" onchange="toggleOtherCategory('f-category','f-category-other')">
              <option value="">Select category…</option>
              <option>Beans & Coffee</option>
              <option>Milk & Dairy</option>
              <option>Syrups & Flavorings</option>
              <option>Pastries</option>
              <option>Supplies</option>
              <option>Equipment</option>
              <option value="Other">Other…</option>
            </select>
            <input class="finput" id="f-category-other" placeholder="Type category name…" style="display:none;margin-top:6px" oninput="syncOtherCategory(this,'f-category')">
          </div>
        </div>
        <div class="form-grid triple" style="margin-bottom:14px">
          <div class="fgroup"><label class="flabel">Quantity *</label><input class="finput" id="f-quantity"
              type="number" min="0" placeholder="0"></div>
          <div class="fgroup"><label class="flabel">Unit</label>
            <select class="fselect" id="f-unit">
              <option>kg</option>
              <option>g</option>
              <option>L</option>
              <option>ml</option>
              <option>pcs</option>
              <option>bags</option>
              <option>boxes</option>
              <option>bottles</option>
            </select>
          </div>
          <div class="fgroup"><label class="flabel">Min Level</label><input class="finput" id="f-minlevel" type="number"
              min="0" placeholder="0"></div>
        </div>
        <div class="form-grid" style="margin-bottom:14px">
          <div class="fgroup"><label class="flabel">Unit Cost (₱)</label><input class="finput" id="f-cost" type="number"
              min="0" step="0.01" placeholder="0.00"></div>
          <div class="fgroup"><label class="flabel">Supplier</label>
            <select class="fselect" id="f-supplier">
              <option value="">Select supplier…</option>
              <option>Highlands Coffee Co.</option>
              <option>Fresh Dairy Farm</option>
              <option>Flavour House PH</option>
              <option>Golden Bakery Supply</option>
              <option>Metro Packaging</option>
              <option>Global Coffee Imports</option>
            </select>
          </div>
        </div>
        <div class="form-grid" style="margin-bottom:14px">
          <div class="fgroup"><label class="flabel">Expiry Date</label><input class="finput" id="f-expiry" type="date">
          </div>
          <div class="fgroup"><label class="flabel">Location / Shelf</label><input class="finput" id="f-location"
              placeholder="e.g. Dry Storage A-3"></div>
        </div>
        <div class="fgroup"><label class="flabel">Notes</label><textarea class="ftextarea" id="f-notes"
            placeholder="Any additional notes…"></textarea></div>
      </div>
      <div class="modal-footer">
        <button class="btn-cancel" onclick="closeModal('itemModal')">Cancel</button>
        <button class="btn-save" onclick="saveItem()">Save Item</button>
      </div>
    </div>
  </div>

  <!-- ══ SUPPLIER MODAL ══ -->
  <div class="modal-backdrop" id="supplierModal">
    <div class="modal">
      <div class="modal-head">
        <div>
          <div class="modal-title">Add Supplier</div>
          <div class="modal-sub">Register a new vendor or supplier</div>
        </div>
        <button class="modal-close" onclick="closeModal('supplierModal')">✕</button>
      </div>
      <div class="modal-body">
        <div class="form-grid" style="margin-bottom:14px">
          <div class="fgroup"><label class="flabel">Company Name *</label><input class="finput" id="sf-name"
              placeholder="e.g. Highlands Coffee Co."></div>
          <div class="fgroup"><label class="flabel">Category</label>
            <select class="fselect" id="sf-type" onchange="toggleOtherCategory('sf-type','sf-type-other')">
              <option>Coffee & Beans</option>
              <option>Dairy</option>
              <option>Bakery</option>
              <option>Flavoring</option>
              <option>Packaging</option>
              <option value="Other">Other…</option>
            </select>
            <input class="finput" id="sf-type-other" placeholder="Type category name…" style="display:none;margin-top:6px" oninput="syncOtherCategory(this,'sf-type')">
          </div>
        </div>
        <div class="form-grid" style="margin-bottom:14px">
          <div class="fgroup"><label class="flabel">Contact Person</label><input class="finput" id="sf-contact"
              placeholder="Full name"></div>
          <div class="fgroup"><label class="flabel">Phone</label><input class="finput" id="sf-phone"
              type="tel" maxlength="11" placeholder="09XX XXX XXXX" oninput="this.value=this.value.replace(/\D/g,'').slice(0,11)"></div>
        </div>
        <div class="form-grid" style="margin-bottom:14px">
          <div class="fgroup"><label class="flabel">Email</label><input class="finput" id="sf-email"
              placeholder="vendor@email.com"></div>
          <div class="fgroup"><label class="flabel">Lead Time (days)</label><input class="finput" id="sf-lead"
              type="number" placeholder="e.g. 3"></div>
        </div>
      </div>
      <div class="modal-footer">
        <button class="btn-cancel" onclick="closeModal('supplierModal')">Cancel</button>
        <button class="btn-save" onclick="saveSupplier()">Save Supplier</button>
      </div>
    </div>
  </div>

  <!-- ══ RESTOCK MODAL ══ -->
  <div class="modal-backdrop" id="restockModal">
    <div class="modal">
      <div class="modal-head">
        <div>
          <div class="modal-title">Restock Item</div>
          <div class="modal-sub" id="restockSub">Update quantity</div>
        </div>
        <button class="modal-close" onclick="closeModal('restockModal')">✕</button>
      </div>
      <div class="modal-body">
        <input type="hidden" id="restock-id">
        <div class="form-grid" style="margin-bottom:14px">
          <div class="fgroup"><label class="flabel">Add Quantity</label><input class="finput" id="restock-qty"
              type="number" min="1" placeholder="e.g. 50"></div>
          <div class="fgroup"><label class="flabel">Delivery Date</label><input class="finput" id="restock-date"
              type="date"></div>
        </div>
        <div class="fgroup"><label class="flabel">Notes</label><textarea class="ftextarea" id="restock-notes"
            placeholder="Batch number, invoice ref…"></textarea></div>
      </div>
      <div class="modal-footer">
        <button class="btn-cancel" onclick="closeModal('restockModal')">Cancel</button>
        <button class="btn-save" onclick="confirmRestock()">Confirm Restock</button>
      </div>
    </div>
  </div>

  <!-- ══ MENU ITEM MODAL ══ -->
  <div class="modal-backdrop" id="menuModal">
    <div class="modal">
      <div class="modal-head">
        <div>
          <div class="modal-title" id="menuModalTitle">Add Menu Item</div>
          <div class="modal-sub">Manage Cafe & Sync menu</div>
        </div>
        <button class="modal-close" onclick="closeModal('menuModal')">✕</button>
      </div>
      <div class="modal-body">
        <input type="hidden" id="mm-id">
        <div class="form-grid" style="margin-bottom:14px">
          <div class="fgroup"><label class="flabel">Item Name *</label><input class="finput" id="mm-name"
              placeholder="e.g. Caramel Latte"></div>
          <div class="fgroup"><label class="flabel">Category *</label>
            <select class="fselect" id="mm-cat">
              <?php foreach ($categories as $c): ?>
                <option value="<?= $c['id'] ?>"><?= $c['icon'] ?>   <?= $c['name'] ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="form-grid" style="margin-bottom:14px">
          <div class="fgroup"><label class="flabel">Price (₱) *</label><input class="finput" id="mm-price" type="number"
              min="0" step="0.01" placeholder="0.00"></div>
          <div class="fgroup"><label class="flabel">Image URL</label><input class="finput" id="mm-img"
              placeholder="https://…"></div>
        </div>
        <div class="fgroup" style="margin-bottom:14px"><label class="flabel">Description</label><textarea
            class="ftextarea" id="mm-desc" placeholder="Describe the item…"></textarea></div>
        <div class="form-grid">
          <div class="fgroup">
            <label class="flabel">Featured</label>
            <div style="display:flex;align-items:center;gap:10px;margin-top:4px">
              <div class="toggle-switch" id="mm-feat-toggle" onclick="this.classList.toggle('on')">
                <div class="toggle-knob"></div>
              </div>
              <span style="font-size:13px;color:var(--text-dim)">Show on homepage</span>
            </div>
          </div>
          <div class="fgroup">
            <label class="flabel">Available</label>
            <div style="display:flex;align-items:center;gap:10px;margin-top:4px">
              <div class="toggle-switch on" id="mm-avail-toggle" onclick="this.classList.toggle('on')">
                <div class="toggle-knob"></div>
              </div>
              <span style="font-size:13px;color:var(--text-dim)">Show on menu</span>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button class="btn-cancel" onclick="closeModal('menuModal')">Cancel</button>
        <button class="btn-save" onclick="saveMenuItem()">Save Item</button>
      </div>
    </div>
  </div>

  <div class="toast-wrap" id="toastWrap"></div>

  <script>
    // ══════════════════════════════════════
    //  BRÛLÉE DB ENGINE (localStorage - unchanged from original)
    // ══════════════════════════════════════
    const BruleeDB = (() => {
      const KEY = 'brulee_db', SV = 2; const SEED = { schemaVersion: SV, inventory: [{ id: 'BRL-001', name: 'Ethiopian Yirgacheffe', category: 'Beans & Coffee', quantity: 28, minLevel: 10, unit: 'kg', cost: 850, supplier: 'Highlands Coffee Co.', expiry: '2026-09-15', location: 'Dry Storage A-1', notes: 'Light roast, fruity', status: 'ok' }, { id: 'BRL-002', name: 'Colombian Supremo Blend', category: 'Beans & Coffee', quantity: 15, minLevel: 10, unit: 'kg', cost: 780, supplier: 'Global Coffee Imports', expiry: '2026-08-20', location: 'Dry Storage A-1', notes: '', status: 'ok' }, { id: 'BRL-003', name: 'Sumatra Dark Roast', category: 'Beans & Coffee', quantity: 6, minLevel: 8, unit: 'kg', cost: 820, supplier: 'Highlands Coffee Co.', expiry: '2026-07-30', location: 'Dry Storage A-2', notes: 'Bold, earthy', status: 'low' }, { id: 'BRL-004', name: 'Whole Milk', category: 'Milk & Dairy', quantity: 45, minLevel: 20, unit: 'L', cost: 68, supplier: 'Fresh Dairy Farm', expiry: '2026-03-14', location: 'Fridge B-1', notes: '', status: 'ok' }, { id: 'BRL-005', name: 'Oat Milk', category: 'Milk & Dairy', quantity: 8, minLevel: 12, unit: 'L', cost: 95, supplier: 'Fresh Dairy Farm', expiry: '2026-04-20', location: 'Fridge B-2', notes: '', status: 'low' }, { id: 'BRL-006', name: 'Almond Milk', category: 'Milk & Dairy', quantity: 0, minLevel: 8, unit: 'L', cost: 105, supplier: 'Fresh Dairy Farm', expiry: '2026-05-01', location: 'Fridge B-2', notes: '', status: 'out' }, { id: 'BRL-007', name: 'Vanilla Syrup', category: 'Syrups & Flavorings', quantity: 12, minLevel: 5, unit: 'bottles', cost: 245, supplier: 'Flavour House PH', expiry: '2027-01-01', location: 'Shelf C-1', notes: '', status: 'ok' }, { id: 'BRL-008', name: 'Caramel Sauce', category: 'Syrups & Flavorings', quantity: 3, minLevel: 5, unit: 'bottles', cost: 220, supplier: 'Flavour House PH', expiry: '2026-12-15', location: 'Shelf C-1', notes: '', status: 'low' }, { id: 'BRL-009', name: 'Hazelnut Syrup', category: 'Syrups & Flavorings', quantity: 9, minLevel: 4, unit: 'bottles', cost: 255, supplier: 'Flavour House PH', expiry: '2027-02-01', location: 'Shelf C-2', notes: '', status: 'ok' }, { id: 'BRL-010', name: 'Matcha Powder (Grade A)', category: 'Syrups & Flavorings', quantity: 2, minLevel: 3, unit: 'kg', cost: 1450, supplier: 'Flavour House PH', expiry: '2026-11-01', location: 'Dry Storage C-3', notes: 'Ceremonial grade', status: 'low' }, { id: 'BRL-011', name: 'Butter Croissants', category: 'Pastries', quantity: 24, minLevel: 12, unit: 'pcs', cost: 45, supplier: 'Golden Bakery Supply', expiry: '2026-03-09', location: 'Display Case', notes: 'Order daily', status: 'ok' }, { id: 'BRL-012', name: 'Hazelnut Financiers', category: 'Pastries', quantity: 18, minLevel: 8, unit: 'pcs', cost: 55, supplier: 'Golden Bakery Supply', expiry: '2026-03-10', location: 'Display Case', notes: '', status: 'ok' }, { id: 'BRL-013', name: 'Sourdough Loaf', category: 'Pastries', quantity: 0, minLevel: 4, unit: 'pcs', cost: 120, supplier: 'Golden Bakery Supply', expiry: '2026-03-09', location: 'Display Case', notes: '', status: 'out' }, { id: 'BRL-014', name: '12oz Paper Cups', category: 'Supplies', quantity: 320, minLevel: 100, unit: 'pcs', cost: 4.5, supplier: 'Metro Packaging', expiry: '', location: 'Stockroom D-1', notes: '', status: 'ok' }, { id: 'BRL-015', name: '16oz Paper Cups', category: 'Supplies', quantity: 180, minLevel: 100, unit: 'pcs', cost: 5.2, supplier: 'Metro Packaging', expiry: '', location: 'Stockroom D-1', notes: '', status: 'ok' }, { id: 'BRL-016', name: 'Espresso Pods', category: 'Beans & Coffee', quantity: 85, minLevel: 40, unit: 'pcs', cost: 18, supplier: 'Global Coffee Imports', expiry: '2026-10-01', location: 'Dry Storage A-3', notes: '', status: 'ok' }, { id: 'BRL-017', name: 'Coconut Milk', category: 'Milk & Dairy', quantity: 6, minLevel: 8, unit: 'L', cost: 88, supplier: 'Fresh Dairy Farm', expiry: '2026-05-15', location: 'Fridge B-3', notes: '', status: 'low' }, { id: 'BRL-018', name: 'Brown Sugar Syrup', category: 'Syrups & Flavorings', quantity: 7, minLevel: 4, unit: 'bottles', cost: 195, supplier: 'Flavour House PH', expiry: '2027-03-01', location: 'Shelf C-2', notes: '', status: 'ok' }], menuItems: [], orders: [], appointments: [], suppliers: [{ id: 'S-001', name: 'Highlands Coffee Co.', type: 'Coffee & Beans', contact: 'Juan Dela Cruz', phone: '+63 917 123 4567', email: 'orders@highlands.ph', lead: 3, emoji: '☕', items: 3, rating: '4.9' }, { id: 'S-002', name: 'Fresh Dairy Farm', type: 'Dairy', contact: 'Maria Santos', phone: '+63 918 234 5678', email: 'supply@freshdairy.ph', lead: 1, emoji: '🥛', items: 4, rating: '4.7' }, { id: 'S-003', name: 'Flavour House PH', type: 'Flavoring', contact: 'Carlos Reyes', phone: '+63 919 345 6789', email: 'trade@flavourhouse.ph', lead: 5, emoji: '🍯', items: 5, rating: '4.8' }, { id: 'S-004', name: 'Golden Bakery Supply', type: 'Bakery', contact: 'Ana Lim', phone: '+63 920 456 7890', email: 'orders@goldenbakery.ph', lead: 1, emoji: '🥐', items: 3, rating: '4.6' }, { id: 'S-005', name: 'Metro Packaging', type: 'Packaging', contact: 'Roy Tan', phone: '+63 921 567 8901', email: 'sales@metropkg.ph', lead: 7, emoji: '📦', items: 2, rating: '4.5' }, { id: 'S-006', name: 'Global Coffee Imports', type: 'Coffee & Beans', contact: 'Mike Chen', phone: '+63 922 678 9012', email: 'b2b@globalcoffee.ph', lead: 10, emoji: '🌍', items: 2, rating: '4.8' }], audit_log: [], _meta: { createdAt: new Date().toISOString(), lastUpdated: new Date().toISOString() } };
      function _load() { try { const r = localStorage.getItem(KEY); if (!r) return null; const d = JSON.parse(r); if (d.schemaVersion !== SV) return null; return d; } catch { return null; } }
      function _save(db) { db._meta.lastUpdated = new Date().toISOString(); localStorage.setItem(KEY, JSON.stringify(db)); window.dispatchEvent(new CustomEvent('brulee:db:updated', { detail: { t: db._meta.lastUpdated } })); }
      function _db() { return _load() || JSON.parse(JSON.stringify(SEED)); }
      function _gid(p) { return p + '-' + Date.now() + '-' + Math.random().toString(36).slice(2, 6).toUpperCase(); }
      function _audit(db, action, table, rid, detail) { db.audit_log.unshift({ id: _gid('LOG'), action, table, recordId: rid, detail, timestamp: new Date().toISOString() }); if (db.audit_log.length > 500) db.audit_log = db.audit_log.slice(0, 500); }
      function _cs(i) { if (i.quantity <= 0) return 'out'; if (i.quantity <= i.minLevel) return 'low'; return 'ok'; }
      const inventory = { getAll() { const db = _db(); return db.inventory.map(i => ({ ...i, status: _cs(i) })); }, add(data) { const db = _db(); const id = 'BRL-' + String(db.inventory.length + 1).padStart(3, '0'); const item = { id, ...data, status: _cs(data) }; db.inventory.push(item); _audit(db, 'INSERT', 'inventory', id, `Added "${data.name}"`); _save(db); return item; }, update(id, data) { const db = _db(); const idx = db.inventory.findIndex(i => i.id === id); if (idx === -1) return null; const u = { ...db.inventory[idx], ...data, status: _cs({ ...db.inventory[idx], ...data }) }; db.inventory[idx] = u; _audit(db, 'UPDATE', 'inventory', id, `Updated "${u.name}"`); _save(db); return u; }, delete(id) { const db = _db(); const it = db.inventory.find(i => i.id === id); if (!it) return false; db.inventory = db.inventory.filter(i => i.id !== id); _audit(db, 'DELETE', 'inventory', id, `Deleted "${it.name}"`); _save(db); return true; }, restock(id, qty, notes = '') { const db = _db(); const idx = db.inventory.findIndex(i => i.id === id); if (idx === -1) return null; db.inventory[idx].quantity += qty; db.inventory[idx].status = _cs(db.inventory[idx]); _audit(db, 'RESTOCK', 'inventory', id, `Restocked +${qty}. ${notes}`); _save(db); return { ...db.inventory[idx] }; }, getLowStock() { return this.getAll().filter(i => i.status === 'low' || i.status === 'out'); }, getStats() { const items = this.getAll(); return { total: items.length, inStock: items.filter(i => i.status === 'ok').length, low: items.filter(i => i.status === 'low').length, out: items.filter(i => i.status === 'out').length, totalValue: items.reduce((a, i) => a + i.quantity * i.cost, 0) }; } };
      const suppliersAPI = { getAll() { return _db().suppliers; }, add(data) { const db = _db(); const id = _gid('SUP'); const s = { id, ...data, items: 0, rating: '—' }; db.suppliers.push(s); _audit(db, 'INSERT', 'suppliers', id, `Added supplier "${data.name}"`); _save(db); return s; } };
      const utils = { init() { if (!_load()) { _save(JSON.parse(JSON.stringify(SEED))); } } };
      utils.init();
      return { inventory, suppliers: suppliersAPI, utils };
    })();

    let inv = BruleeDB.inventory.getAll();
    let suppliers = BruleeDB.suppliers.getAll();
    function _syncFromDB() { inv = BruleeDB.inventory.getAll(); suppliers = BruleeDB.suppliers.getAll(); }

    let editingId = null, currentFilter = 'all', currentSort = { key: 'id', dir: 1 }, currentPage = 1;
    const PAGE_SIZE = 8;

    // ══ VIEWS ══
    function showView(name, btn) {
      document.querySelectorAll('.view').forEach(v => v.classList.remove('active'));
      document.querySelectorAll('.nav-btn').forEach(b => b.classList.remove('active'));
      document.getElementById('view-' + name).classList.add('active');
      if (btn) btn.classList.add('active');
      const titles = { dashboard: 'Dashboard', orders: 'Orders', reservations: 'Reservations', messages: 'Messages', 'menu-mgmt': 'Menu Items', inventory: 'Inventory', alerts: 'Alerts', suppliers: 'Suppliers', reports: 'Reports', settings: 'Settings' };
      document.getElementById('topbarTitle').textContent = titles[name] || name;
      closeSidebar();
      if (name === 'dashboard') renderDashboard();
      if (name === 'inventory') renderTable();
      if (name === 'alerts') renderAlerts();
      if (name === 'suppliers') renderSuppliers();
    }

    function calcStatus(item) { if (item.quantity <= 0) return 'out'; if (item.quantity <= item.minLevel) return 'low'; return 'ok'; }
    function syncStatuses() { inv = inv.map(i => ({ ...i, status: calcStatus(i) })); }

    // ══ DASHBOARD ══
    function renderDashboard() {
      _syncFromDB(); inv = inv;
      const total = inv.length, inStock = inv.filter(i => i.status === 'ok').length, low = inv.filter(i => i.status === 'low').length, out = inv.filter(i => i.status === 'out').length;
      document.getElementById('statTotal').textContent = total;
      document.getElementById('statInStock').textContent = inStock;
      document.getElementById('statInStockPct').textContent = Math.round(inStock / total * 100) + '% healthy';
      document.getElementById('statLow').textContent = low;
      document.getElementById('statOut').textContent = out;
      updateBadges(low + out);
      renderBarChart(); renderDonut(); renderDashAlerts();
    }
    function updateBadges(count) {
      const b = document.getElementById('sideAlertBadge'), b2 = document.getElementById('sideAlertCount'), dot = document.getElementById('notifDot');
      if (b) b.textContent = count; if (b2) b2.textContent = count; dot.style.display = count > 0 ? 'block' : 'none';
    }
    function renderBarChart() {
      const cats = ['Beans & Coffee', 'Milk & Dairy', 'Syrups & Flavorings', 'Pastries', 'Supplies'], labels = ['Beans', 'Dairy', 'Syrups', 'Pastry', 'Supply'];
      const chart = document.getElementById('barChart'); chart.innerHTML = '';
      const maxQ = Math.max(...inv.map(i => i.quantity), 1), maxH = 130;
      cats.forEach((cat, i) => {
        const items = inv.filter(it => it.category === cat);
        const total = items.reduce((a, b) => a + b.quantity, 0), minSum = items.reduce((a, b) => a + b.minLevel, 0);
        const h1 = Math.max(4, Math.round((total / (maxQ * cats.length / 1.5)) * maxH));
        const h2 = Math.max(2, Math.round((minSum / (maxQ * cats.length / 1.5)) * maxH));
        const g = document.createElement('div'); g.className = 'bar-group';
        g.innerHTML = `<div class="bar stock" style="height:${Math.min(h1, maxH)}px" title="${cat}: ${total}"></div><div class="bar usage" style="height:${Math.min(h2, maxH)}px" title="Min: ${minSum}"></div><div class="bar-label">${labels[i]}</div>`;
        chart.appendChild(g);
      });
    }
    function renderDonut() {
      const cats = ['Beans & Coffee', 'Milk & Dairy', 'Syrups & Flavorings', 'Pastries', 'Supplies'], colors = ['#C4956A', '#8B5E3C', '#5C3317', '#4ADE80', '#7DD3FC'];
      const total = inv.length; document.getElementById('donutTotal').textContent = total;
      const circ = 2 * Math.PI * 58; let offset = 0;
      const leg = document.getElementById('donutLegend'); leg.innerHTML = '';
      cats.forEach((cat, i) => {
        const count = inv.filter(it => it.category === cat).length;
        const pct = count / total, dash = pct * circ, gap = circ - dash;
        const el = document.getElementById('donut' + (i + 1));
        el.setAttribute('stroke-dasharray', `${dash} ${gap}`);
        el.setAttribute('stroke-dashoffset', -offset);
        offset += dash;
        leg.innerHTML += `<div class="donut-row"><div class="donut-row-left"><div class="legend-dot" style="background:${colors[i]}"></div>${cat}</div><div class="donut-row-val">${count}</div></div>`;
      });
    }
    function renderDashAlerts() {
      const critical = inv.filter(i => i.status === 'out'), warn = inv.filter(i => i.status === 'low');
      const c = document.getElementById('dashAlerts');
      if (!critical.length && !warn.length) { c.innerHTML = ''; return; }
      let html = '<div style="margin-bottom:8px;font-size:11px;letter-spacing:.15em;text-transform:uppercase;color:var(--text-dim);">⚠ Requires Attention</div><div class="alerts-list" style="margin-bottom:0">';
      critical.slice(0, 2).forEach(i => { html += `<div class="alert-item critical"><div class="alert-icon">🚨</div><div class="alert-body"><div class="alert-name">${i.name}</div><div class="alert-msg">Out of stock — 0 ${i.unit} remaining</div></div><button class="alert-action" onclick="openRestockModal('${i.id}')">Restock</button></div>`; });
      warn.slice(0, 2).forEach(i => { html += `<div class="alert-item warning"><div class="alert-icon">⚠️</div><div class="alert-body"><div class="alert-name">${i.name}</div><div class="alert-msg">Low stock — ${i.quantity} ${i.unit} left</div></div><button class="alert-action" onclick="openRestockModal('${i.id}')">Restock</button></div>`; });
      html += '</div>'; c.innerHTML = html;
    }

    // ══ INVENTORY TABLE ══
    function getFiltered() {
      let data = [...inv];
      if (currentFilter !== 'all') data = data.filter(i => i.category === currentFilter);
      const q = document.getElementById('searchInput')?.value?.toLowerCase() || '';
      if (q) data = data.filter(i => i.name.toLowerCase().includes(q) || i.category.toLowerCase().includes(q) || i.id.toLowerCase().includes(q) || i.supplier.toLowerCase().includes(q));
      data.sort((a, b) => { let av = a[currentSort.key], bv = b[currentSort.key]; if (typeof av === 'string') return av.localeCompare(bv) * currentSort.dir; return (av - bv) * currentSort.dir; });
      return data;
    }
    function renderTable() {
      syncStatuses(); const data = getFiltered(); const total = data.length, pages = Math.ceil(total / PAGE_SIZE);
      if (currentPage > pages) currentPage = 1;
      const slice = data.slice((currentPage - 1) * PAGE_SIZE, currentPage * PAGE_SIZE);
      const tbody = document.getElementById('inventoryTbody'), empty = document.getElementById('inventoryEmpty');
      if (!slice.length) { tbody.innerHTML = ''; empty.style.display = 'block'; }
      else {
        empty.style.display = 'none';
        tbody.innerHTML = slice.map(item => {
          const pct = item.minLevel > 0 ? Math.min(100, Math.round(item.quantity / item.minLevel * 50)) : 100;
          const barColor = item.status === 'out' ? 'var(--red)' : item.status === 'low' ? 'var(--yellow)' : 'var(--green)';
          const badge = item.status === 'out' ? '<span class="badge badge-red">🚨 Out</span>' : item.status === 'low' ? '<span class="badge badge-yellow">⚠ Low</span>' : '<span class="badge badge-green">✓ In Stock</span>';
          const exp = item.expiry ? new Date(item.expiry).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }) : '—';
          return `<tr onclick="openEditModal('${item.id}')"><td><div class="td-id">${item.id}</div></td><td><div class="td-name">${item.name}</div><div class="td-unit">${item.location || '—'}</div></td><td><span class="badge badge-dim">${item.category}</span></td><td><div class="stock-bar-wrap"><div class="stock-qty" style="color:${barColor}">${item.quantity} <span style="color:var(--text-dim);font-size:10px">${item.unit}</span></div><div class="stock-bar-bg"><div class="stock-bar-fill" style="width:${pct}%;background:${barColor}"></div></div></div></td><td>${badge}</td><td style="font-size:12.5px;color:var(--text-dim)">${item.supplier || '—'}</td><td style="font-family:'DM Mono',monospace;font-size:12.5px">₱${Number(item.cost).toFixed(2)}</td><td style="font-size:12px;color:var(--text-dim)">${exp}</td><td onclick="event.stopPropagation()"><div class="td-actions"><div class="act-btn" onclick="openRestockModal('${item.id}')" title="Restock">+</div><div class="act-btn" onclick="openEditModal('${item.id}')" title="Edit">✏️</div><div class="act-btn del" onclick="deleteItem('${item.id}')" title="Delete">🗑</div></div></td></tr>`;
        }).join('');
      }
      document.getElementById('tableFooterText').textContent = `Showing ${slice.length} of ${total} items`;
      renderPagination(pages);
    }
    function renderPagination(pages) { const el = document.getElementById('pagination'); if (pages <= 1) { el.innerHTML = ''; return; } let html = ''; for (let p = 1; p <= pages; p++)html += `<button class="page-btn ${p === currentPage ? 'active' : ''}" onclick="goPage(${p})">${p}</button>`; el.innerHTML = html; }
    function goPage(p) { currentPage = p; renderTable(); }
    function sortTable(key) { if (currentSort.key === key) currentSort.dir *= -1; else { currentSort.key = key; currentSort.dir = 1; } renderTable(); }
    function filterCat(cat, btn) { currentFilter = cat; currentPage = 1; document.querySelectorAll('.filter-tab').forEach(t => t.classList.remove('active')); if (btn) btn.classList.add('active'); renderTable(); }
    function handleSearch() { currentPage = 1; renderTable(); }

    // ══ ALERTS ══
    function renderAlerts() {
      syncStatuses();
      const critical = inv.filter(i => i.status === 'out'), warn = inv.filter(i => i.status === 'low');
      const el = document.getElementById('alertsList'); let html = '';
      if (!critical.length && !warn.length) { html = '<div class="empty-state"><div>✅</div><p>All items are well stocked. No alerts at this time.</p></div>'; }
      else {
        critical.forEach(i => { html += `<div class="alert-item critical"><div class="alert-icon">🚨</div><div class="alert-body"><div class="alert-name">${i.name} <span style="font-size:11px;color:var(--text-dim)">${i.id}</span></div><div class="alert-msg">Out of stock — 0 ${i.unit} remaining. Last supplier: ${i.supplier}</div></div><button class="alert-action" onclick="openRestockModal('${i.id}')">Restock Now</button></div>`; });
        warn.forEach(i => { const pct = Math.round(i.quantity / i.minLevel * 100); html += `<div class="alert-item warning"><div class="alert-icon">⚠️</div><div class="alert-body"><div class="alert-name">${i.name} <span style="font-size:11px;color:var(--text-dim)">${i.id}</span></div><div class="alert-msg">${i.quantity} ${i.unit} remaining (${pct}% of minimum: ${i.minLevel} ${i.unit})</div></div><button class="alert-action" onclick="openRestockModal('${i.id}')">Restock</button></div>`; });
      }
      el.innerHTML = html;
    }

    // ══ SUPPLIERS ══
    function renderSuppliers() {
      document.getElementById('suppliersGrid').innerHTML = suppliers.map(s => `<div class="supplier-card"><div class="supplier-top"><div class="supplier-avatar">${s.emoji}</div><div><div class="supplier-name">${s.name}</div><div class="supplier-type">${s.type}</div></div></div><div class="supplier-row"><span>Contact</span><strong>${s.contact}</strong></div><div class="supplier-row"><span>Phone</span><strong>${s.phone}</strong></div><div class="supplier-row"><span>Email</span><strong style="font-size:11.5px">${s.email}</strong></div><div class="supplier-row"><span>Lead Time</span><strong>${s.lead} day${s.lead !== 1 ? 's' : ''}</strong></div><div class="supplier-row"><span>Items Supplied</span><strong>${s.items}</strong></div><div class="supplier-row"><span>Rating</span><strong style="color:var(--yellow)">★ ${s.rating}</strong></div></div>`).join('');
    }

    // ══ MODALS (Inventory) ══
    function toggleOtherCategory(selectId, inputId) {
      const sel = document.getElementById(selectId);
      const inp = document.getElementById(inputId);
      if (!inp) return;
      if (sel.value === 'Other') {
        inp.style.display = 'block';
        inp.focus();
      } else {
        inp.style.display = 'none';
        inp.value = '';
      }
    }
    function syncOtherCategory(input, selectId) {
      // keep select on "Other" visually; actual value is read from input
    }
    function getCategoryValue(selectId, inputId) {
      const sel = document.getElementById(selectId);
      const inp = document.getElementById(inputId);
      if (sel && sel.value === 'Other' && inp && inp.value.trim()) {
        return inp.value.trim();
      }
      return sel ? sel.value : '';
    }
        function openAddModal() { editingId = null; document.getElementById('modalTitle').textContent = 'Add New Item'; document.getElementById('modalSub').textContent = 'Fill in inventory details below';['name', 'category', 'quantity', 'unit', 'minlevel', 'cost', 'supplier', 'expiry', 'location', 'notes'].forEach(f => { const el = document.getElementById('f-' + f); if (el) el.value = ''; }); document.getElementById('f-unit').value = 'kg'; document.getElementById('f-category-other').style.display='none'; document.getElementById('f-category-other').value=''; openModal('itemModal'); }
    function openEditModal(id) { const item = inv.find(i => i.id === id); if (!item) return; editingId = id; document.getElementById('modalTitle').textContent = 'Edit Item'; document.getElementById('modalSub').textContent = `Editing ${item.name}`; document.getElementById('f-name').value = item.name; document.getElementById('f-category').value = item.category; document.getElementById('f-quantity').value = item.quantity; document.getElementById('f-unit').value = item.unit; document.getElementById('f-minlevel').value = item.minLevel; document.getElementById('f-cost').value = item.cost; document.getElementById('f-supplier').value = item.supplier; document.getElementById('f-expiry').value = item.expiry; document.getElementById('f-location').value = item.location; document.getElementById('f-notes').value = item.notes; openModal('itemModal'); }
    function saveItem() {
      const name = document.getElementById('f-name').value.trim(), category = getCategoryValue('f-category','f-category-other'), qty = parseFloat(document.getElementById('f-quantity').value);
      if (!name) { showToast('⚠️ Item name is required', 'warn'); return; } if (!category) { showToast('⚠️ Please select a category', 'warn'); return; } if (isNaN(qty) || qty < 0) { showToast('⚠️ Enter a valid quantity', 'warn'); return; }
      const data = { name, category, quantity: qty, unit: document.getElementById('f-unit').value, minLevel: parseFloat(document.getElementById('f-minlevel').value) || 0, cost: parseFloat(document.getElementById('f-cost').value) || 0, supplier: document.getElementById('f-supplier').value, expiry: document.getElementById('f-expiry').value, location: document.getElementById('f-location').value, notes: document.getElementById('f-notes').value };
      data.status = calcStatus(data);
      if (editingId) { BruleeDB.inventory.update(editingId, data); showToast(`✅ ${name} updated`, 'success'); }
      else { BruleeDB.inventory.add(data); showToast(`✅ ${name} added`, 'success'); }
      _syncFromDB(); inv = BruleeDB.inventory.getAll(); closeModal('itemModal'); renderDashboard(); renderTable();
    }
    function deleteItem(id) { const item = inv.find(i => i.id === id); if (!item) return; if (!confirm(`Delete "${item.name}"?`)) return; BruleeDB.inventory.delete(id); _syncFromDB(); inv = BruleeDB.inventory.getAll(); showToast(`🗑 ${item.name} removed`, 'warn'); renderTable(); renderDashboard(); }
    function openRestockModal(id) { const item = inv.find(i => i.id === id); if (!item) return; document.getElementById('restock-id').value = id; document.getElementById('restockSub').textContent = `Restocking: ${item.name} (current: ${item.quantity} ${item.unit})`; document.getElementById('restock-qty').value = ''; document.getElementById('restock-date').value = new Date().toISOString().split('T')[0]; document.getElementById('restock-notes').value = ''; openModal('restockModal'); }
    function confirmRestock() { const id = document.getElementById('restock-id').value, qty = parseFloat(document.getElementById('restock-qty').value); if (isNaN(qty) || qty <= 0) { showToast('⚠️ Enter a valid quantity', 'warn'); return; } BruleeDB.inventory.restock(id, qty, document.getElementById('restock-notes').value); _syncFromDB(); inv = BruleeDB.inventory.getAll(); showToast(`✅ Restocked +${qty}`, 'success'); closeModal('restockModal'); renderDashboard(); renderTable(); renderAlerts(); }
    function openSupplierModal() { openModal('supplierModal'); }
    function saveSupplier() { const name = document.getElementById('sf-name').value.trim(); if (!name) { showToast('⚠️ Company name required', 'warn'); return; } const emojis = { 'Coffee & Beans': '☕', 'Dairy': '🥛', 'Bakery': '🥐', 'Flavoring': '🍯', 'Packaging': '📦', 'Other': '🏢' }; const type = getCategoryValue('sf-type','sf-type-other'); BruleeDB.suppliers.add({ name, type, contact: document.getElementById('sf-contact').value, phone: document.getElementById('sf-phone').value, email: document.getElementById('sf-email').value, lead: parseInt(document.getElementById('sf-lead').value) || 3, emoji: emojis[type] || '🏢' }); _syncFromDB(); showToast(`✅ ${name} added as supplier`, 'success'); closeModal('supplierModal'); renderSuppliers(); }

    // ══  Cafe & Sync FUNCTIONS ══
    function ajaxPost(data) { return fetch('admin.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(data) }).then(r => r.json()); }

    function updateOrderStatus(id, status, sel) {
      const row = sel.closest('tr');
      const curStatus = row.dataset.status;
      const terminalStatuses = ['completed','cancelled','refunded'];
      const blocked = terminalStatuses.includes(curStatus) && !terminalStatuses.includes(status);
      if (blocked) {
        sel.value = curStatus;
        showToast(`⛔ Cannot change a ${curStatus} order`, 'error');
        return;
      }
      ajaxPost({ ajax: 'update_order', id, status }).then(r => {
        if (r.ok) {
          const statusLabels = {
            pending: 'Pending', accepted: 'Accepted', preparing: 'Preparing',
            for_delivery: 'Out for Delivery', ready_pickup: 'Ready for Pickup',
            completed: 'Completed', cancelled: 'Cancelled',
            refund_requested: 'Refund Requested', refunded: 'Refunded'
          };
          showToast(`✅ Order #${String(id).padStart(5,'0')} → ${statusLabels[status] || status}`, 'success');
          const badge = row.querySelector('.badge');
          const cls = {
            pending:'badge-yellow', accepted:'badge-blue', preparing:'badge-purple',
            for_delivery:'badge-green', ready_pickup:'badge-latte',
            completed:'badge-green', cancelled:'badge-red',
            refund_requested:'badge-yellow', refunded:'badge-dim'
          };
          badge.className = 'badge ' + (cls[status] || 'badge-dim');
          badge.textContent = statusLabels[status] || status;
          row.dataset.status = status;
          // Disable irreversible options after terminal state
          const isTerminal = ['completed','cancelled','refunded'].includes(status);
          Array.from(sel.options).forEach(opt => {
            if (isTerminal) opt.disabled = !['completed','cancelled','refunded'].includes(opt.value);
          });
          // Show invoice modal automatically when order is marked completed
          if (status === 'completed' && r.invoice) {
            showInvoiceModal(r.invoice);
            const cells = row.querySelectorAll('td');
            const invCell = cells[cells.length - 1];
            invCell.innerHTML = `<div style="display:flex;flex-direction:column;gap:4px;align-items:center">
          <button onclick="showAdminInvoice(${id})"
            style="background:rgba(196,149,106,.15);color:var(--latte);border:1px solid rgba(196,149,106,.3);border-radius:6px;padding:4px 9px;font-size:11px;font-weight:600;cursor:pointer;font-family:inherit;white-space:nowrap;transition:all .15s"
            onmouseover="this.style.background='rgba(196,149,106,.28)'" onmouseout="this.style.background='rgba(196,149,106,.15)'"
            title="View invoice in modal">🧾 View</button>
          <a href="invoice.php?order_id=${id}" target="_blank"
            style="background:rgba(74,222,128,.1);color:var(--green);border:1px solid rgba(74,222,128,.25);border-radius:6px;padding:4px 9px;font-size:11px;font-weight:600;cursor:pointer;white-space:nowrap;text-decoration:none;transition:all .15s"
            onmouseover="this.style.background='rgba(74,222,128,.22)'" onmouseout="this.style.background='rgba(74,222,128,.1)'"
            title="Open printable invoice page">🖨 Print</a>
        </div>`;
          }
        } else {
          sel.value = curStatus;
          showToast(r.reason ? `⛔ ${r.reason}` : '❌ Update failed', 'error');
        }
      });
    }

    // ── ADMIN: Re-open invoice modal for any completed order ──────────
    function showAdminInvoice(id) {
      showToast('⏳ Loading invoice…', 'info');
      ajaxPost({ ajax: 'get_invoice', id }).then(r => {
        if (r.ok && r.invoice) showInvoiceModal(r.invoice);
        else showToast('❌ Invoice not found', 'error');
      });
    }

    // ── INVOICE MODAL ─────────────────────────────────────────────────
    let currentInvoiceId = null;

    function showInvoiceModal(inv) {
      currentInvoiceId = inv.order_id;
      const pad = n => String(n).padStart(5, '0');
      const fmt = n => parseFloat(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      const esc = s => String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

      // Meta
      const date = new Date(inv.created_at.replace(' ', 'T'));
      document.getElementById('invMeta').innerHTML =
        `<div>Order #${pad(inv.order_id)}</div><div>${date.toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })}</div><div>${date.toLocaleTimeString('en-PH', { hour: '2-digit', minute: '2-digit' })}</div>`;

      // Customer
      document.getElementById('invCustomer').innerHTML =
        `${esc(inv.customer_name)}<br><span style="font-size:.8rem;color:#888">${esc(inv.customer_email || '')}</span><br><span style="font-size:.8rem;color:#888">${esc(inv.customer_phone || '')}</span>`;

      // Type
      const typeLabel = inv.order_type === 'delivery' ? '🛵 Delivery' : '🏠 Pickup';
      document.getElementById('invType').textContent = typeLabel;

      // Address
      if (inv.order_type === 'delivery' && inv.delivery_address) {
        document.getElementById('invAddressSection').style.display = 'block';
        document.getElementById('invAddress').textContent = inv.delivery_address;
      } else { document.getElementById('invAddressSection').style.display = 'none'; }

      // Items
      let itemsHtml = '';
      let subtotal = 0;
      (inv.items || []).forEach(item => {
        const s = parseFloat(item.sub || 0);
        subtotal += s;
        itemsHtml += `<tr>
      <td>${esc(item.name)}</td>
      <td style="color:#888">${esc(item.size === 'regular' ? '—' : item.size)}</td>
      <td style="text-align:center">${item.qty}</td>
      <td style="text-align:right">₱${fmt(item.unit)}</td>
      <td>₱${fmt(item.sub)}</td>
    </tr>`;
      });
      document.getElementById('invItems').innerHTML = itemsHtml || '<tr><td colspan="5" style="color:#aaa;text-align:center">No items</td></tr>';

      // Totals
      const total = parseFloat(inv.total || subtotal);
      document.getElementById('invTotals').innerHTML = `
    <div class="inv-total-row"><span>Subtotal</span><span>₱${fmt(subtotal)}</span></div>
    <div class="inv-total-row grand"><span>Total Paid</span><span>₱${fmt(total)}</span></div>`;

      // Notes
      if (inv.notes) {
        document.getElementById('invNotesSection').style.display = 'block';
        document.getElementById('invNotes').textContent = inv.notes;
      } else { document.getElementById('invNotesSection').style.display = 'none'; }

      // Show overlay
      const overlay = document.getElementById('invoiceOverlay');
      overlay.style.display = 'flex';
    }

    function closeInvoice() {
      document.getElementById('invoiceOverlay').style.display = 'none';
    }

    function printInvoice() {
      window.print();
    }

    function openInvoicePage(id) {
      window.open('invoice.php?order_id=' + id, '_blank');
    }
    function updateResStatus(id, status, sel) {
      const prevStatus = sel.closest('tr').dataset.status;
      ajaxPost({ ajax: 'update_res', id, status }).then(r => {
        if (r.ok) {
          showToast(`\u2705 Reservation \u2192 ${status}`, 'success');
          const row = sel.closest('tr'); const badge = row.querySelector('.badge');
          const cls = { pending: 'badge-yellow', confirmed: 'badge-green', cancelled: 'badge-red' };
          badge.className = 'badge ' + (cls[status] || 'badge-dim'); badge.textContent = status.charAt(0).toUpperCase() + status.slice(1);
          row.dataset.status = status;
        } else {
          sel.value = prevStatus; // revert dropdown
          showToast(r.reason ? `\u26d4 ${r.reason}` : 'Update failed', 'error');
        }
      });
    }
    function markRead(id) {
      ajaxPost({ ajax: 'mark_read', id }).then(r => {
        if (r.ok) {
          showToast('✅ Message marked as read', 'success');
          const row = document.getElementById('msg-row-' + id);
          row.querySelector('.badge')?.remove();
          row.insertCell(0);
          row.cells[0].innerHTML = '<span style="color:var(--text-mute);font-size:12px">Read</span>';
          row.style.background = '';
          row.dataset.read = '1';
          const btn = row.querySelector('.act-btn'); if (btn && btn.textContent === '✓') btn.remove();
        }
      });
    }

    // ══ ORDER FILTER ══
    function filterOrderStatus(status, btn) {
      document.querySelectorAll('#view-orders .filter-tab').forEach(t => t.classList.remove('active'));
      if (btn) btn.classList.add('active');
      document.querySelectorAll('#ordersTbody tr').forEach(row => {
        row.style.display = (status === 'all' || row.dataset.status === status) ? '' : 'none';
      });
    }
    function filterResStatus(status, btn) {
      document.querySelectorAll('#view-reservations .filter-tab').forEach(t => t.classList.remove('active'));
      if (btn) btn.classList.add('active');
      document.querySelectorAll('#resTbody tr').forEach(row => {
        row.style.display = (status === 'all' || row.dataset.status === status) ? '' : 'none';
      });
    }
    function filterMsgRead(type, btn) {
      document.querySelectorAll('#view-messages .filter-tab').forEach(t => t.classList.remove('active'));
      if (btn) btn.classList.add('active');
      document.querySelectorAll('#msgTbody tr').forEach(row => {
        const isRead = row.dataset.read === '1';
        row.style.display = (type === 'all' || (type === 'read' && isRead) || (type === 'unread' && !isRead)) ? '' : 'none';
      });
    }
    function filterMenuCat(cat, btn) {
      document.querySelectorAll('#menuCatTabs .filter-tab').forEach(t => t.classList.remove('active'));
      if (btn) btn.classList.add('active');
      document.querySelectorAll('#menuMgmtTbody tr').forEach(row => {
        row.style.display = (cat === 'all' || row.dataset.cat === cat) ? '' : 'none';
      });
    }

    // ══ MENU ITEM MODAL ══
    function openMenuModal(id, name, cat, desc, price, img, feat, avail) {
      document.getElementById('mm-id').value = id || '';
      document.getElementById('mm-name').value = name || '';
      document.getElementById('mm-cat').value = cat || '1';
      document.getElementById('mm-desc').value = desc || '';
      document.getElementById('mm-price').value = price || '';
      document.getElementById('mm-img').value = img || '';
      const ft = document.getElementById('mm-feat-toggle');
      ft.classList.toggle('on', !!feat);
      const at = document.getElementById('mm-avail-toggle');
      at.classList.toggle('on', avail === undefined ? true : !!avail);
      document.getElementById('menuModalTitle').textContent = id ? 'Edit Menu Item' : 'Add Menu Item';
      openModal('menuModal');
    }
    function saveMenuItem() {
      const id = document.getElementById('mm-id').value;
      const name = document.getElementById('mm-name').value.trim();
      const price = parseFloat(document.getElementById('mm-price').value);
      if (!name) { showToast('⚠️ Item name is required', 'warn'); return; }
      if (isNaN(price) || price <= 0) { showToast('⚠️ Enter a valid price', 'warn'); return; }
      const data = { ajax: 'save_menu_item', id, name, category_id: document.getElementById('mm-cat').value, description: document.getElementById('mm-desc').value, price, image_url: document.getElementById('mm-img').value, is_featured: document.getElementById('mm-feat-toggle').classList.contains('on') ? 1 : 0, is_available: document.getElementById('mm-avail-toggle').classList.contains('on') ? 1 : 0 };
      ajaxPost(data).then(r => {
        if (r.ok) { showToast(`✅ "${name}" saved successfully`, 'success'); closeModal('menuModal'); setTimeout(() => location.reload(), 1000); }
        else showToast('❌ Save failed', 'error');
      });
    }
    function deleteMenuItem(id, name) {
      if (!confirm(`Delete "${name}" from the menu? This cannot be undone.`)) return;
      ajaxPost({ ajax: 'delete_menu', id }).then(r => {
        if (r.ok) { showToast(`🗑 "${name}" removed from menu`, 'warn'); document.getElementById('menu-row-' + id)?.remove(); }
        else showToast('❌ Delete failed', 'error');
      });
    }
    function toggleFeatured(id, el) {
      el.classList.toggle('on');
      const val = el.classList.contains('on') ? 1 : 0;
      ajaxPost({ ajax: 'toggle_featured', id, val }).then(r => { if (r.ok) showToast(val ? '⭐ Added to featured' : 'Featured removed', 'success'); });
    }
    function toggleAvailable(id, el) {
      el.classList.toggle('on');
      const val = el.classList.contains('on') ? 1 : 0;
      ajaxPost({ ajax: 'toggle_available', id, val }).then(r => { if (r.ok) showToast(val ? '✅ Item now available' : 'Item hidden from menu', 'success'); });
    }

    // ══ MODAL HELPERS ══
    function openModal(id) { document.getElementById(id).classList.add('open'); document.body.style.overflow = 'hidden'; }
    function closeModal(id) { document.getElementById(id).classList.remove('open'); document.body.style.overflow = ''; }
    document.querySelectorAll('.modal-backdrop').forEach(b => { b.addEventListener('click', e => { if (e.target === b) closeModal(b.id); }); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') document.querySelectorAll('.modal-backdrop.open').forEach(b => closeModal(b.id)); });

    // ══ SIDEBAR ══
    function openSidebar() { document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('open'); document.body.style.overflow = 'hidden'; }
    function closeSidebar() { document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('open'); document.body.style.overflow = ''; }

    // ══ EXPORT ══
    function exportCSV() {
      const headers = ['ID', 'Name', 'Category', 'Quantity', 'Unit', 'Min Level', 'Cost', 'Supplier', 'Expiry', 'Location', 'Status'];
      const rows = inv.map(i => [i.id, `"${i.name}"`, `"${i.category}"`, i.quantity, i.unit, i.minLevel, i.cost, `"${i.supplier}"`, i.expiry, `"${i.location}"`, i.status]);
      const csv = [headers.join(','), ...rows.map(r => r.join(','))].join('\n');
      const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' })); a.download = 'CafeSync_inventory_' + new Date().toISOString().split('T')[0] + '.csv'; a.click();
      showToast('⬇️ CSV exported', 'success');
    }

    // ══ TOAST ══
    function showToast(msg, type = 'info') {
      const wrap = document.getElementById('toastWrap'); const t = document.createElement('div');
      t.className = `toast ${type === 'success' ? 't-green' : type === 'warn' ? 't-yellow' : type === 'error' ? 't-red' : ''}`;
      t.textContent = msg; wrap.appendChild(t);
      setTimeout(() => t.classList.add('show'), 10);
      setTimeout(() => { t.classList.remove('show'); setTimeout(() => t.remove(), 400); }, 3200);
    }

    // ══ INIT ══
    renderDashboard();
    renderTable();
  </script>

  <!-- ══ INVOICE MODAL ══ -->
  <div id="invoiceOverlay"
    style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:2000;align-items:center;justify-content:center;padding:1rem;">
    <div id="invoiceBox"
      style="background:#fff;color:#1a1a1a;border-radius:12px;width:100%;max-width:560px;max-height:90vh;overflow-y:auto;box-shadow:0 20px 80px rgba(0,0,0,.5);font-family:'DM Mono',monospace,sans-serif;">
      <!-- Print styles injected inline so they work when printing -->
      <style>
        #invoiceBox {
          font-size: 13px;
        }

        .inv-head {
          background: #1a0a00;
          color: #d4a956;
          padding: 1.5rem 2rem;
          border-radius: 12px 12px 0 0;
          display: flex;
          justify-content: space-between;
          align-items: flex-start;
        }

        .inv-brand {
          font-size: 1.4rem;
          font-weight: 700;
          letter-spacing: 1px;
        }

        .inv-brand small {
          display: block;
          font-size: .7rem;
          letter-spacing: 2px;
          color: #c4956a;
          margin-top: 2px;
          font-weight: 400;
        }

        .inv-meta {
          text-align: right;
          font-size: .72rem;
          line-height: 1.7;
          color: #c4956a;
        }

        .inv-body {
          padding: 1.5rem 2rem;
        }

        .inv-section {
          margin-bottom: 1.2rem;
        }

        .inv-label {
          font-size: .65rem;
          letter-spacing: .12em;
          text-transform: uppercase;
          color: #888;
          margin-bottom: .3rem;
        }

        .inv-val {
          font-size: .9rem;
          color: #1a1a1a;
          font-weight: 600;
        }

        .inv-divider {
          border: none;
          border-top: 1px dashed #ddd;
          margin: 1rem 0;
        }

        .inv-table {
          width: 100%;
          border-collapse: collapse;
          font-size: .82rem;
        }

        .inv-table th {
          text-align: left;
          font-size: .65rem;
          text-transform: uppercase;
          letter-spacing: .1em;
          color: #888;
          padding: .4rem 0;
          border-bottom: 1px solid #eee;
        }

        .inv-table td {
          padding: .5rem 0;
          border-bottom: 1px solid #f5f5f5;
          vertical-align: top;
        }

        .inv-table td:last-child {
          text-align: right;
          font-weight: 600;
        }

        .inv-total-row {
          display: flex;
          justify-content: space-between;
          align-items: center;
          padding: .5rem 0;
        }

        .inv-total-row.grand {
          border-top: 2px solid #1a0a00;
          margin-top: .5rem;
          padding-top: .8rem;
          font-size: 1rem;
          font-weight: 700;
          color: #1a0a00;
        }

        .inv-footer {
          background: #fdf8f2;
          border-top: 1px dashed #ddd;
          padding: 1rem 2rem;
          text-align: center;
          font-size: .72rem;
          color: #888;
          border-radius: 0 0 12px 12px;
        }

        .inv-actions {
          display: flex;
          gap: .7rem;
          justify-content: flex-end;
          padding: 1rem 2rem;
          border-top: 1px solid #eee;
        }

        .inv-btn {
          padding: .6rem 1.4rem;
          border-radius: 50px;
          font-size: .82rem;
          font-weight: 700;
          cursor: pointer;
          border: none;
          font-family: inherit;
          transition: all .2s;
        }

        .inv-btn.print {
          background: #1a0a00;
          color: #d4a956;
        }

        .inv-btn.print:hover {
          background: #2d1200;
        }

        .inv-btn.open {
          background: transparent;
          border: 1px solid #ccc;
          color: #555;
        }

        .inv-btn.open:hover {
          border-color: #1a0a00;
          color: #1a0a00;
        }

        .inv-btn.close-inv {
          background: transparent;
          border: 1px solid #f87171;
          color: #f87171;
        }

        .inv-btn.close-inv:hover {
          background: #f87171;
          color: #fff;
        }

        @media print {
          body * {
            visibility: hidden !important;
          }

          #invoiceBox,
          #invoiceBox * {
            visibility: visible !important;
          }

          #invoiceBox {
            position: fixed !important;
            inset: 0 !important;
            max-height: none !important;
            border-radius: 0 !important;
            box-shadow: none !important;
            overflow: visible !important;
          }

          .inv-actions {
            display: none !important;
          }
        }
      </style>
      <div class="inv-head">
        <div>
          <div class="inv-brand">☕ Cafe & Sync<small>Official Receipt</small></div>
        </div>
        <div class="inv-meta" id="invMeta"></div>
      </div>
      <div class="inv-body">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;" class="inv-section">
          <div>
            <div class="inv-label">Billed To</div>
            <div class="inv-val" id="invCustomer"></div>
          </div>
          <div>
            <div class="inv-label">Order Type</div>
            <div class="inv-val" id="invType"></div>
          </div>
        </div>
        <div class="inv-section" id="invAddressSection" style="display:none">
          <div class="inv-label">Delivery Address</div>
          <div class="inv-val" id="invAddress"></div>
        </div>
        <hr class="inv-divider">
        <table class="inv-table">
          <thead>
            <tr>
              <th>Item</th>
              <th>Size</th>
              <th>Qty</th>
              <th>Unit</th>
              <th>Subtotal</th>
            </tr>
          </thead>
          <tbody id="invItems"></tbody>
        </table>
        <hr class="inv-divider">
        <div id="invTotals"></div>
        <div class="inv-section" id="invNotesSection" style="display:none;margin-top:.8rem;">
          <div class="inv-label">Notes</div>
          <div class="inv-val" id="invNotes"></div>
        </div>
      </div>
      <div class="inv-footer">Thank you for visiting Cafe & Sync! ☕ &nbsp;·&nbsp; This is your official receipt.
        &nbsp;·&nbsp; 6 Boles Fairmont, Quezon City</div>
      <div class="inv-actions">
        <button class="inv-btn open" onclick="openInvoicePage(currentInvoiceId)">🔗 Open Full Page</button>
        <button class="inv-btn print" onclick="printInvoice()">🖨 Print Invoice</button>
        <button class="inv-btn close-inv" onclick="closeInvoice()">✕ Close</button>
      </div>
    </div>
  </div>

</body>

</html>