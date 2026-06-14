<?php
require_once 'config.php';
requireLogin();
$user = currentUser();

// ── Notification AJAX ───────────────────────────────────────────
if (isset($_POST['ajax_notif'])) {
    // Suppress any warnings/notices that would corrupt JSON output
    @ob_end_clean(); ob_start();
    header('Content-Type: application/json');
    $db  = getDB();
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!$uid) { ob_end_clean(); echo json_encode(['ok'=>false,'reason'=>'not_logged_in']); $db->close(); exit; }
    if ($_POST['ajax_notif'] === 'fetch') {
        $res = $db->query("SELECT * FROM notifications WHERE user_id=$uid ORDER BY created_at DESC LIMIT 30");
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $unread = 0;
        foreach ($rows as $r) if (!$r['is_read']) $unread++;
        ob_end_clean();
        echo json_encode(['ok'=>true,'notifications'=>$rows,'unread'=>$unread]);
    } elseif ($_POST['ajax_notif'] === 'mark_read') {
        $nid = (int)($_POST['id'] ?? 0);
        if ($nid) $db->query("UPDATE notifications SET is_read=1 WHERE id=$nid AND user_id=$uid");
        else       $db->query("UPDATE notifications SET is_read=1 WHERE user_id=$uid");
        ob_end_clean();
        echo json_encode(['ok'=>true]);
    } else {
        ob_end_clean();
        echo json_encode(['ok'=>false]);
    }
    $db->close(); exit;
}
// ── End Notification AJAX ───────────────────────────────────────

// ── Address Management AJAX ─────────────────────────────────────
if (isset($_POST['ajax_address'])) {
    @ob_end_clean(); ob_start();
    header('Content-Type: application/json');
    $db  = getDB();
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!$uid) { ob_end_clean(); echo json_encode(['ok'=>false]); $db->close(); exit; }

    $action = $_POST['ajax_address'];

    if ($action === 'list') {
        $res  = $db->query("SELECT * FROM user_addresses WHERE user_id=$uid ORDER BY is_default DESC, id ASC");
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        ob_end_clean();
        echo json_encode(['ok'=>true,'addresses'=>$rows]);

    } elseif ($action === 'add') {
        $label   = $db->real_escape_string(trim($_POST['label']   ?? 'Home'));
        $address = $db->real_escape_string(trim($_POST['address'] ?? ''));
        $isDefault = !empty($_POST['is_default']) ? 1 : 0;
        if (!$address) { ob_end_clean(); echo json_encode(['ok'=>false,'msg'=>'Address is required.']); $db->close(); exit; }
        if ($isDefault) $db->query("UPDATE user_addresses SET is_default=0 WHERE user_id=$uid");
        $db->query("INSERT INTO user_addresses (user_id,label,address,is_default) VALUES ($uid,'$label','$address',$isDefault)");
        $newId = $db->insert_id;
        ob_end_clean();
        echo json_encode(['ok'=>true,'id'=>$newId]);

    } elseif ($action === 'set_default') {
        $aid = (int)($_POST['address_id'] ?? 0);
        $db->query("UPDATE user_addresses SET is_default=0 WHERE user_id=$uid");
        $db->query("UPDATE user_addresses SET is_default=1 WHERE id=$aid AND user_id=$uid");
        ob_end_clean();
        echo json_encode(['ok'=>true]);

    } elseif ($action === 'delete') {
        $aid = (int)($_POST['address_id'] ?? 0);
        $db->query("DELETE FROM user_addresses WHERE id=$aid AND user_id=$uid");
        // If deleted was default, set next as default
        $db->query("UPDATE user_addresses SET is_default=1 WHERE user_id=$uid ORDER BY id ASC LIMIT 1");
        ob_end_clean();
        echo json_encode(['ok'=>true]);

    } elseif ($action === 'edit') {
        $aid     = (int)($_POST['address_id'] ?? 0);
        $label   = $db->real_escape_string(trim($_POST['label']   ?? ''));
        $address = $db->real_escape_string(trim($_POST['address'] ?? ''));
        if (!$address) { ob_end_clean(); echo json_encode(['ok'=>false,'msg'=>'Address is required.']); $db->close(); exit; }
        $db->query("UPDATE user_addresses SET label='$label', address='$address' WHERE id=$aid AND user_id=$uid");
        ob_end_clean();
        echo json_encode(['ok'=>true]);
    } else {
        ob_end_clean();
        echo json_encode(['ok'=>false]);
    }
    $db->close(); exit;
}
// ── End Address AJAX ─────────────────────────────────────────────

$success = false;
$error   = '';
$orderId = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['place_order'])) {
    $db         = getDB();
    $uid        = (int)$_SESSION['user_id'];
    $name       = $db->real_escape_string(trim($_POST['customer_name'] ?? ''));
    $email      = $db->real_escape_string($user['email']);
    $phone      = $db->real_escape_string(trim($_POST['customer_phone'] ?? $user['phone'] ?? ''));
    $orderType  = in_array($_POST['order_type']??'pickup',['pickup','delivery']) ? $_POST['order_type'] : 'pickup';
    $address    = $db->real_escape_string(trim($_POST['delivery_address'] ?? ''));
    $notes      = $db->real_escape_string(trim($_POST['notes'] ?? ''));
    $items      = json_decode($_POST['cart_items'] ?? '[]', true);
    $total      = floatval($_POST['total_amount'] ?? 0);

    if (empty($name))  $error = 'Please enter your name.';
    elseif (!empty($phone) && (strlen(preg_replace('/\D/','',$phone)) !== 11)) $error = 'Phone number must be exactly 11 digits.';
    elseif (empty($items)) $error = 'Your cart is empty.';
    elseif ($orderType === 'delivery' && empty($address)) $error = 'Please enter a delivery address.';
    else {
        // Re-fetch all prices from DB to prevent price tampering
        $itemIds = implode(',', array_map(fn($i)=>(int)$i['id'], $items));
        $priceMap = [];
        if ($itemIds) {
            $priceRows = $db->query("SELECT id, base_price, price_small, price_medium, price_large FROM menu_items WHERE id IN ($itemIds)")->fetch_all(MYSQLI_ASSOC);
            foreach ($priceRows as $p) $priceMap[$p['id']] = $p;
        }
        // Recalculate total from verified DB prices
        $total = 0;
        foreach ($items as $item) {
            $mid  = (int)$item['id'];
            $qty  = max(1,(int)$item['qty']);
            $size = $item['size'] ?? 'regular';
            $p    = $priceMap[$mid] ?? null;
            if (!$p) continue;
            $price = match($size) {
                'small'  => floatval($p['price_small']  ?: $p['base_price']),
                'medium' => floatval($p['price_medium'] ?: $p['base_price']),
                'large'  => floatval($p['price_large']  ?: $p['base_price']),
                default  => floatval($p['base_price']),
            };
            $total += $price * $qty;
        }
        $db->query("INSERT INTO orders (user_id,customer_name,customer_email,customer_phone,order_type,delivery_address,total_amount,notes,status)
                    VALUES ($uid,'$name','$email','$phone','$orderType','$address',$total,'$notes','pending')");
        $orderId = $db->insert_id;
        foreach ($items as $item) {
            $mid  = (int)$item['id'];
            $qty  = max(1,(int)$item['qty']);
            $size = $db->real_escape_string($item['size'] ?? 'regular');
            $p    = $priceMap[$mid] ?? null;
            if (!$p) continue;
            $price = match($size) {
                'small'  => floatval($p['price_small']  ?: $p['base_price']),
                'medium' => floatval($p['price_medium'] ?: $p['base_price']),
                'large'  => floatval($p['price_large']  ?: $p['base_price']),
                default  => floatval($p['base_price']),
            };
            $sub = $price * $qty;
            $db->query("INSERT INTO order_items (order_id,menu_item_id,size,quantity,unit_price,subtotal)
                        VALUES ($orderId,$mid,'$size',$qty,$price,$sub)");
        }
        $success = true;
    }
    $db->close();
}

// Customer cancel
if (isset($_GET['cancel_order']) && is_numeric($_GET['cancel_order'])) {
    $db  = getDB();
    $oid = (int)$_GET['cancel_order'];
    $uid = (int)$_SESSION['user_id'];
    // Only allow cancel if status = pending AND belongs to user
    $db->query("UPDATE orders SET status='cancelled' WHERE id=$oid AND user_id=$uid AND status='pending'");
    $db->close();
    header('Location: order.php?tab=myorders'); exit;
}

// Refund request
if (isset($_GET['refund_order']) && is_numeric($_GET['refund_order'])) {
    $db  = getDB();
    $oid = (int)$_GET['refund_order'];
    $uid = (int)$_SESSION['user_id'];
    $db->query("UPDATE orders SET status='refund_requested' WHERE id=$oid AND user_id=$uid AND status='completed'");
    $db->close();
    header('Location: order.php?tab=myorders'); exit;
}

// Safe query helper — returns [] on failure instead of fatal-crashing
function safeQuery(mysqli $db, string $sql): array {
    $res = $db->query($sql);
    if (!$res || $res === true) return [];
    return $res->fetch_all(MYSQLI_ASSOC);
}
function safeQueryOne(mysqli $db, string $sql): ?array {
    $res = $db->query($sql);
    if (!$res || $res === true) return null;
    return $res->fetch_assoc() ?: null;
}

// Fetch menu
$db         = getDB();
$menuItems  = safeQuery($db, "SELECT m.*, c.name as cat_name FROM menu_items_view m JOIN categories c ON m.category_id=c.id WHERE m.is_available=1 ORDER BY m.name ASC");
$categories = safeQuery($db, "SELECT * FROM categories ORDER BY sort_order,id");

// Fetch user orders
$uid       = (int)$_SESSION['user_id'];
// Fetch saved addresses
$userAddresses = safeQuery($db, "SELECT * FROM user_addresses WHERE user_id=$uid ORDER BY is_default DESC, id ASC");
$defaultAddress = '';
foreach ($userAddresses as $ua) { if ($ua['is_default']) { $defaultAddress = $ua['address']; break; } }

$myOrders  = safeQuery($db, "SELECT o.*, GROUP_CONCAT(CONCAT(oi.quantity,'× ',m.name,' (',oi.size,')') SEPARATOR ', ') as items_list
                          FROM orders o
                          LEFT JOIN order_items oi ON o.id=oi.order_id
                          LEFT JOIN menu_items m ON oi.menu_item_id=m.id
                          WHERE o.user_id=$uid
                          GROUP BY o.id ORDER BY o.created_at DESC LIMIT 30");

// Unread notifications count for bell badge
$_notifRow   = safeQueryOne($db, "SELECT COUNT(*) as c FROM notifications WHERE user_id=$uid AND is_read=0");
$unreadNotif = (int)($_notifRow['c'] ?? 0);

$db->close();

$activeTab = $_GET['tab'] ?? 'order';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Order — Cafe & Sync</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,600;1,400&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
:root{
  --bg:#0E0B09;--surface:#141009;--card:#18140F;--card2:#1E1A14;
  --border:rgba(196,149,106,.15);--border2:rgba(196,149,106,.08);
  --caramel:#C4956A;--gold:#D4A956;--cream:#F5ECD7;
  --text:#D0BFA5;--muted:#7A6A54;--dim:#3D3020;
  --green:#4ADE80;--yellow:#FCD34D;--red:#F87171;--blue:#7DD3FC;--purple:#C084FC;
  --radius:14px;--shadow:0 8px 40px rgba(0,0,0,.4);
}
*{margin:0;padding:0;box-sizing:border-box;}
html{scroll-behavior:smooth;}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;}

/* NAV */
nav{position:sticky;top:0;z-index:500;display:flex;align-items:center;justify-content:space-between;padding:0 5%;height:66px;background:rgba(14,11,9,.95);backdrop-filter:blur(14px);border-bottom:1px solid var(--border);}
.nav-logo{font-family:'Cormorant Garamond',serif;font-size:1.6rem;color:var(--gold);text-decoration:none;}
.nav-logo em{color:var(--caramel);font-style:italic;}
.nav-right{display:flex;align-items:center;gap:1.2rem;}
.nav-link{color:var(--text);text-decoration:none;font-size:.82rem;font-weight:500;letter-spacing:.05em;text-transform:uppercase;transition:color .2s;}
.nav-link:hover{color:var(--gold);}
.nav-user{font-size:.8rem;color:var(--muted);}
.nav-user strong{color:var(--caramel);}
.logout-btn{font-size:.78rem;color:var(--muted);text-decoration:none;border:1px solid var(--border);padding:.3rem .8rem;border-radius:50px;transition:all .2s;}
.logout-btn:hover{border-color:var(--red);color:var(--red);}

/* TABS */
.page-tabs{display:flex;gap:0;border-bottom:1px solid var(--border);background:var(--surface);padding:0 5%;}
.page-tab{padding:1rem 1.5rem;font-size:.83rem;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:var(--muted);cursor:pointer;border-bottom:2px solid transparent;transition:all .2s;text-decoration:none;display:inline-block;}
.page-tab.active{color:var(--gold);border-bottom-color:var(--gold);}

/* ORDER LAYOUT */
.order-wrap{display:grid;grid-template-columns:1fr 360px;gap:1.5rem;padding:2rem 5%;max-width:1380px;margin:0 auto;}
@media(max-width:900px){.order-wrap{grid-template-columns:1fr;}}

/* CONTROLS */
.controls{display:flex;align-items:center;gap:.8rem;flex-wrap:wrap;margin-bottom:1.2rem;}
.search-input{flex:1;min-width:180px;padding:.7rem 1rem;background:var(--card2);border:1.5px solid var(--border);border-radius:50px;font-family:'DM Sans',sans-serif;font-size:.85rem;color:var(--cream);outline:none;transition:border .2s;}
.search-input:focus{border-color:var(--caramel);}
.search-input::placeholder{color:var(--muted);}
.sort-select{padding:.65rem 1rem;background:var(--card2);border:1.5px solid var(--border);border-radius:50px;font-family:'DM Sans',sans-serif;font-size:.82rem;color:var(--text);outline:none;cursor:pointer;}
.cat-tabs{display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:1.2rem;}
.cat-tab{padding:.38rem .9rem;border-radius:50px;border:1.5px solid var(--border);background:none;cursor:pointer;font-size:.78rem;font-family:'DM Sans',sans-serif;color:var(--muted);font-weight:500;transition:all .2s;}
.cat-tab.active{background:var(--caramel);color:#0E0B09;border-color:var(--caramel);}

/* MENU GRID */
.menu-panel{background:var(--card);border-radius:var(--radius);padding:1.5rem;box-shadow:var(--shadow);}
.menu-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:1rem;max-height:calc(100vh - 300px);overflow-y:auto;padding-right:.3rem;}
.menu-grid::-webkit-scrollbar{width:4px;}
.menu-grid::-webkit-scrollbar-thumb{background:var(--dim);border-radius:2px;}

.item-card{border:1.5px solid var(--border2);border-radius:12px;overflow:hidden;transition:all .22s;background:var(--card2);}
.item-card:hover{border-color:var(--caramel);transform:translateY(-2px);}
.item-card.hidden{display:none;}
.item-img{width:100%;height:100px;object-fit:cover;display:block;}
.item-img-placeholder{width:100%;height:100px;background:var(--dim);display:flex;align-items:center;justify-content:center;font-size:2rem;}
.item-body{padding:.7rem;}
.item-name{font-size:.82rem;font-weight:600;color:var(--cream);margin-bottom:.15rem;line-height:1.3;}
.item-cat{font-size:.68rem;color:var(--muted);text-transform:uppercase;letter-spacing:.08em;margin-bottom:.3rem;}
.item-shelf{font-size:.65rem;color:var(--dim);letter-spacing:.05em;margin-bottom:.4rem;}
.item-price{color:var(--caramel);font-weight:700;font-size:.88rem;margin-bottom:.5rem;}
.add-btn{width:100%;padding:.45rem;background:rgba(196,149,106,.12);color:var(--caramel);border:1px solid rgba(196,149,106,.2);cursor:pointer;font-family:'DM Sans',sans-serif;font-size:.75rem;font-weight:600;border-radius:0 0 10px 10px;transition:all .2s;letter-spacing:.05em;text-transform:uppercase;}
.add-btn:hover{background:var(--caramel);color:#0E0B09;}

/* SIZE MODAL */
.modal-backdrop{position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:500;display:none;align-items:center;justify-content:center;padding:1rem;}
.modal-backdrop.open{display:flex;}
.size-modal{background:var(--card);border:1px solid var(--border);border-radius:var(--radius);padding:2rem;width:100%;max-width:340px;}
.size-modal h3{font-family:'Cormorant Garamond',serif;font-size:1.4rem;color:var(--cream);margin-bottom:1.2rem;}
.size-opts{display:flex;flex-direction:column;gap:.6rem;margin-bottom:1.2rem;}
.size-opt{display:flex;align-items:center;justify-content:space-between;padding:.75rem 1rem;border:1.5px solid var(--border);border-radius:10px;cursor:pointer;transition:all .2s;}
.size-opt.selected,.size-opt:hover{border-color:var(--caramel);background:rgba(196,149,106,.08);}
.size-opt .sz-label{font-size:.88rem;font-weight:600;color:var(--cream);}
.size-opt .sz-price{font-size:.9rem;font-weight:700;color:var(--caramel);}
.size-modal-btns{display:flex;gap:.6rem;}
.modal-cancel{flex:1;padding:.75rem;background:none;border:1px solid var(--border);border-radius:50px;color:var(--muted);font-family:'DM Sans',sans-serif;font-weight:600;cursor:pointer;transition:all .2s;}
.modal-cancel:hover{border-color:var(--red);color:var(--red);}
.modal-add{flex:2;padding:.75rem;background:var(--caramel);border:none;border-radius:50px;color:#0E0B09;font-family:'DM Sans',sans-serif;font-weight:700;cursor:pointer;transition:all .2s;}
.modal-add:hover{background:var(--gold);}

/* CART */
.cart-panel{position:sticky;top:80px;}
.cart-box{background:var(--card);border:1px solid var(--border);border-radius:var(--radius);padding:1.5rem;box-shadow:var(--shadow);margin-bottom:1rem;}
.cart-title{font-family:'Cormorant Garamond',serif;font-size:1.3rem;color:var(--cream);margin-bottom:1rem;display:flex;align-items:center;gap:.5rem;}
.cart-empty{text-align:center;color:var(--muted);font-size:.85rem;padding:1.5rem 0;}
.cart-item{display:flex;align-items:center;gap:.7rem;padding:.6rem 0;border-bottom:1px solid var(--border2);}
.cart-item:last-child{border-bottom:none;}
.ci-name{flex:1;font-size:.83rem;font-weight:600;color:var(--cream);}
.ci-size{font-size:.7rem;color:var(--muted);}
.ci-qty{display:flex;align-items:center;gap:.4rem;}
.qty-btn{width:22px;height:22px;background:var(--dim);border:none;border-radius:4px;color:var(--text);cursor:pointer;font-size:1rem;display:flex;align-items:center;justify-content:center;transition:background .2s;}
.qty-btn:hover{background:var(--caramel);color:#0E0B09;}
.ci-sub{font-size:.82rem;font-weight:700;color:var(--caramel);min-width:55px;text-align:right;}
.cart-total{padding:.8rem 0;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;font-weight:700;color:var(--cream);}
.cart-total span:last-child{color:var(--gold);font-size:1.1rem;}

/* ORDER TYPE */
.order-type-toggle{display:flex;background:var(--dim);border-radius:50px;padding:3px;margin-bottom:1rem;}
.ot-btn{flex:1;padding:.55rem;border-radius:50px;border:none;font-family:'DM Sans',sans-serif;font-size:.8rem;font-weight:600;cursor:pointer;transition:all .22s;color:var(--muted);background:none;}
.ot-btn.active{background:var(--caramel);color:#0E0B09;}

/* FORM */
.form-group{margin-bottom:.9rem;}
.form-group label{display:block;font-size:.7rem;font-weight:600;letter-spacing:.12em;text-transform:uppercase;color:var(--muted);margin-bottom:.35rem;}
.form-group input,.form-group textarea{width:100%;padding:.75rem .9rem;background:var(--card2);border:1.5px solid var(--border);border-radius:10px;font-family:'DM Sans',sans-serif;font-size:.85rem;color:var(--cream);outline:none;transition:border .2s;resize:vertical;}
.form-group input:focus,.form-group textarea:focus{border-color:var(--caramel);}
.form-group input::placeholder,.form-group textarea::placeholder{color:var(--dim);}
.place-btn{width:100%;padding:1rem;background:var(--caramel);color:#0E0B09;border:none;border-radius:50px;font-family:'DM Sans',sans-serif;font-weight:700;font-size:.95rem;cursor:pointer;transition:all .25s;margin-top:.4rem;letter-spacing:.03em;}
.place-btn:hover{background:var(--gold);transform:translateY(-1px);}
.place-btn:disabled{opacity:.4;cursor:not-allowed;transform:none;}
.err-msg{background:rgba(248,113,113,.1);border:1px solid rgba(248,113,113,.2);color:var(--red);padding:.7rem 1rem;border-radius:8px;font-size:.82rem;margin-bottom:.8rem;}

/* SUCCESS */
.success-box{max-width:560px;margin:4rem auto;background:var(--card);border:1px solid var(--border);border-radius:var(--radius);padding:3rem;text-align:center;box-shadow:var(--shadow);}
.success-box h2{font-family:'Cormorant Garamond',serif;font-size:2rem;color:var(--cream);margin:.8rem 0 .5rem;}
.success-box p{color:var(--muted);margin-bottom:.4rem;font-size:.9rem;}
.order-num{font-family:'Cormorant Garamond',serif;font-size:3rem;color:var(--gold);font-weight:600;}
.success-actions{display:flex;gap:.8rem;justify-content:center;margin-top:1.5rem;flex-wrap:wrap;}
.btn-outline{padding:.7rem 1.5rem;border:1px solid var(--border);border-radius:50px;color:var(--text);text-decoration:none;font-size:.83rem;font-weight:600;transition:all .2s;}
.btn-outline:hover{border-color:var(--caramel);color:var(--caramel);}
.btn-solid{padding:.7rem 1.5rem;background:var(--caramel);border:none;border-radius:50px;color:#0E0B09;text-decoration:none;font-size:.83rem;font-weight:700;cursor:pointer;transition:all .2s;}
.btn-solid:hover{background:var(--gold);}

/* MY ORDERS */
.orders-tab-wrap{padding:2rem 5%;max-width:900px;margin:0 auto;}
.order-card{background:var(--card);border:1px solid var(--border);border-radius:var(--radius);padding:1.4rem;margin-bottom:1rem;transition:border .2s;}
.order-card:hover{border-color:rgba(196,149,106,.3);}
.oc-top{display:flex;align-items:flex-start;justify-content:space-between;gap:1rem;margin-bottom:.7rem;}
.oc-id{font-family:'Cormorant Garamond',serif;font-size:1.1rem;color:var(--cream);}
.oc-date{font-size:.75rem;color:var(--muted);}
.oc-items{font-size:.82rem;color:var(--text);margin-bottom:.5rem;line-height:1.5;}
.oc-meta{display:flex;align-items:center;gap:.8rem;flex-wrap:wrap;}
.oc-total{font-weight:700;color:var(--caramel);}
.oc-type{font-size:.72rem;text-transform:uppercase;letter-spacing:.1em;color:var(--muted);}
.status-badge{padding:.25rem .7rem;border-radius:50px;font-size:.72rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase;}
.s-pending{background:rgba(252,211,77,.1);color:var(--yellow);}
.s-accepted{background:rgba(125,211,252,.1);color:var(--blue);}
.s-preparing{background:rgba(192,132,252,.1);color:var(--purple);}
.s-for_delivery{background:rgba(74,222,128,.12);color:var(--green);}
.s-ready_pickup{background:rgba(74,222,128,.12);color:var(--green);}
.s-completed{background:rgba(74,222,128,.08);color:rgba(74,222,128,.6);}
.s-cancelled{background:rgba(248,113,113,.08);color:var(--red);}
.s-refund_requested{background:rgba(252,211,77,.08);color:var(--yellow);}
.s-refunded{background:rgba(125,211,252,.08);color:var(--blue);}
.cancel-link{font-size:.75rem;color:var(--red);text-decoration:none;opacity:.7;transition:opacity .2s;}
.cancel-link:hover{opacity:1;}
.refund-link{font-size:.75rem;color:var(--muted);text-decoration:none;border:1px solid var(--border);padding:.2rem .6rem;border-radius:50px;transition:all .2s;}
.refund-link:hover{border-color:var(--yellow);color:var(--yellow);}
.empty-orders{text-align:center;padding:4rem 2rem;color:var(--muted);}
.empty-orders div{font-size:3rem;margin-bottom:1rem;}

/* STATUS PROGRESS */
.status-track{display:flex;align-items:center;gap:0;margin:.6rem 0;overflow:hidden;}
.st-step{flex:1;height:4px;background:var(--dim);transition:background .4s;}
.st-step.done{background:var(--caramel);}
.st-step.active{background:var(--gold);}
@keyframes pulse{0%,100%{opacity:1;transform:scale(1);}50%{opacity:.5;transform:scale(1.3);}}
/* NOTIFICATION BELL */
.notif-bell{position:relative;background:none;border:1px solid var(--border);border-radius:50px;padding:.3rem .7rem;font-size:1rem;cursor:pointer;color:var(--cream);transition:all .2s;display:flex;align-items:center;gap:.3rem;}
.notif-bell:hover{border-color:var(--gold);color:var(--gold);}
.notif-badge{position:absolute;top:-6px;right:-6px;background:var(--red);color:#fff;font-size:.6rem;font-weight:700;border-radius:50%;min-width:18px;height:18px;display:flex;align-items:center;justify-content:center;padding:0 3px;line-height:1;}

/* NOTIFICATION PANEL */
.notif-overlay{display:none;position:fixed;inset:0;z-index:1500;background:rgba(0,0,0,.35);}
.notif-overlay.open{display:block;}
.notif-panel{position:fixed;top:70px;right:1.5rem;z-index:1501;width:380px;max-width:calc(100vw - 2rem);background:var(--card);border:1px solid var(--border);border-radius:var(--radius);box-shadow:0 12px 50px rgba(0,0,0,.5);transform:translateY(-8px);opacity:0;visibility:hidden;transition:transform .22s,opacity .22s,visibility .22s;}
.notif-panel.open{transform:translateY(0);opacity:1;visibility:visible;}
.notif-hdr{display:flex;align-items:center;justify-content:space-between;padding:1rem 1.2rem;border-bottom:1px solid var(--border);}
.notif-mark-all{background:none;border:1px solid var(--border);border-radius:50px;padding:.25rem .7rem;font-size:.72rem;color:var(--muted);cursor:pointer;font-family:'DM Sans',sans-serif;transition:all .2s;}
.notif-mark-all:hover{border-color:var(--caramel);color:var(--caramel);}
.notif-close{background:none;border:none;color:var(--muted);font-size:1rem;cursor:pointer;padding:.2rem .4rem;transition:color .2s;}
.notif-close:hover{color:var(--red);}
.notif-list{max-height:480px;overflow-y:auto;padding:.5rem 0;}
.notif-list::-webkit-scrollbar{width:4px;}
.notif-list::-webkit-scrollbar-thumb{background:var(--dim);border-radius:2px;}
.notif-empty{text-align:center;padding:2.5rem 1rem;color:var(--muted);font-size:.85rem;}
.notif-item{padding:.9rem 1.2rem;border-bottom:1px solid var(--border2);cursor:pointer;transition:background .15s;display:flex;gap:.8rem;align-items:flex-start;}
.notif-item:hover{background:rgba(196,149,106,.06);}
.notif-item.unread{background:rgba(196,149,106,.07);}
.notif-item.unread .notif-dot{display:block;}
.notif-dot{display:none;width:8px;height:8px;border-radius:50%;background:var(--caramel);flex-shrink:0;margin-top:5px;}
.notif-icon{font-size:1.3rem;flex-shrink:0;}
.notif-body{flex:1;min-width:0;}
.notif-title{font-size:.85rem;font-weight:700;color:var(--cream);margin-bottom:.25rem;}
.notif-msg{font-size:.78rem;color:var(--muted);white-space:pre-line;line-height:1.5;}
.notif-invoice{background:rgba(212,169,86,.06);border:1px solid rgba(212,169,86,.18);border-radius:8px;padding:.6rem .8rem;margin-top:.5rem;font-size:.75rem;color:var(--text);white-space:pre-line;font-family:'DM Mono',monospace,sans-serif;line-height:1.6;}
.notif-time{font-size:.68rem;color:var(--muted);margin-top:.3rem;}
/* ADDRESS SELECT */
.addr-select{width:100%;padding:.75rem .9rem;background:var(--card2);border:1.5px solid var(--border);border-radius:10px;font-family:'DM Sans',sans-serif;font-size:.85rem;color:var(--cream);outline:none;transition:border .2s;cursor:pointer;}
.addr-select:focus{border-color:var(--caramel);}

/* ADDRESS MANAGER MODAL */
.addr-modal-backdrop{position:fixed;inset:0;background:rgba(0,0,0,.75);z-index:600;display:none;align-items:center;justify-content:center;padding:1rem;}
.addr-modal-backdrop.open{display:flex;}
.addr-modal{background:var(--card);border:1px solid var(--border);border-radius:var(--radius);padding:2rem;width:100%;max-width:480px;max-height:90vh;overflow-y:auto;}
.addr-modal h3{font-family:'Cormorant Garamond',serif;font-size:1.4rem;color:var(--cream);margin-bottom:1.2rem;}
.addr-form-row{display:flex;gap:.7rem;margin-bottom:.9rem;}
.addr-label-group{width:120px;flex-shrink:0;}
.addr-label-select{width:100%;padding:.75rem .9rem;background:var(--card2);border:1.5px solid var(--border);border-radius:10px;font-family:'DM Sans',sans-serif;font-size:.85rem;color:var(--cream);outline:none;transition:border .2s;cursor:pointer;}
.addr-label-select:focus{border-color:var(--caramel);}
.addr-modal .form-group{margin-bottom:.9rem;}
.addr-modal-btns{display:flex;gap:.6rem;margin-top:1.2rem;}
</style>
</head>
<body>
<nav>
  <a href="index.php" class="nav-logo">Cafe <em>&</em> Sync</a>
  <div class="nav-right">
    <a href="index.php" class="nav-link">Home</a>
    <a href="menu.php" class="nav-link">Menu</a>
    <a href="reservation.php" class="nav-link">Reserve</a>
    <span class="nav-user">Hi, <strong><?= htmlspecialchars($user['name']) ?></strong></span>
    <button class="notif-bell" id="notifBell" onclick="toggleNotifPanel()" title="Notifications">
      🔔<span class="notif-badge" id="notifBadge"<?= $unreadNotif ? '' : ' style="display:none"' ?>><?= $unreadNotif ?></span>
    </button>
    <a href="logout.php" class="logout-btn">Sign Out</a>
  </div>
</nav>

<!-- NOTIFICATION PANEL -->
<div class="notif-overlay" id="notifOverlay" onclick="toggleNotifPanel()"></div>
<div class="notif-panel" id="notifPanel">
  <div class="notif-hdr">
    <span style="font-weight:700;color:var(--cream)">🔔 Notifications</span>
    <div style="display:flex;gap:.5rem;align-items:center">
      <button class="notif-mark-all" onclick="markAllRead()">Mark all read</button>
      <button class="notif-close" onclick="toggleNotifPanel()">✕</button>
    </div>
  </div>
  <div class="notif-list" id="notifList"><div class="notif-empty">Loading…</div></div>
</div>

<div class="page-tabs">
  <a href="order.php?tab=order" class="page-tab <?= $activeTab==='order'?'active':'' ?>">☕ Place Order</a>
  <a href="order.php?tab=myorders" class="page-tab <?= $activeTab==='myorders'?'active':'' ?>">📋 My Orders</a>
  <a href="order.php?tab=addresses" class="page-tab <?= $activeTab==='addresses'?'active':'' ?>">📍 My Addresses</a>
</div>

<?php if ($success): ?>
<div style="padding:2rem 5%">
<div class="success-box">
  <div style="font-size:3.5rem">🎉</div>
  <h2>Order Placed!</h2>
  <div class="order-num">#<?= str_pad($orderId,5,'0',STR_PAD_LEFT) ?></div>
  <p>Your order has been received and is <strong style="color:var(--yellow)">pending</strong>.</p>
  <p style="margin-top:.3rem">We'll start preparing it shortly.</p>
  <div class="success-actions">
    <a href="order.php?tab=myorders" class="btn-solid">Track My Order →</a>
    <a href="order.php" class="btn-outline">Order More</a>
  </div>
</div>
</div>
<?php elseif ($activeTab === 'order'): ?>

<div class="order-wrap">
  <!-- MENU PANEL -->
  <div class="menu-panel">
    <div class="controls">
      <input type="text" class="search-input" id="searchInput" placeholder="Search menu…" oninput="filterMenu()">
      <select class="sort-select" id="sortSelect" onchange="filterMenu()">
        <option value="az">A → Z</option>
        <option value="za">Z → A</option>
        <option value="lh">Price: Low → High</option>
        <option value="hl">Price: High → Low</option>
      </select>
    </div>
    <div class="cat-tabs">
      <button class="cat-tab active" onclick="filterCat('all',this)">All</button>
      <?php foreach($categories as $c): ?>
      <button class="cat-tab" onclick="filterCat('<?= $c['id'] ?>',this)"><?= htmlspecialchars($c['icon'].' '.$c['name']) ?></button>
      <?php endforeach; ?>
    </div>
    <div class="menu-grid" id="menuGrid">
      <?php foreach($menuItems as $item):
        $hasSizes = $item['price_small'] || $item['price_medium'] || $item['price_large'];
        $basePrice = floatval($item['base_price']);
        $displayPrice = $hasSizes ? min(array_filter([$item['price_small'],$item['price_medium'],$item['price_large']])) : $basePrice;
      ?>
      <div class="item-card"
           data-cat="<?= $item['category_id'] ?>"
           data-name="<?= htmlspecialchars(strtolower($item['name'])) ?>"
           data-price="<?= $displayPrice ?>"
           data-id="<?= $item['id'] ?>"
           data-has-sizes="<?= $hasSizes ? '1' : '0' ?>"
           data-base="<?= $basePrice ?>"
           data-small="<?= $item['price_small'] ?>"
           data-medium="<?= $item['price_medium'] ?>"
           data-large="<?= $item['price_large'] ?>"
           data-item-name="<?= htmlspecialchars($item['name']) ?>">
        <?php if($item['image_url']): ?>
        <img src="<?= htmlspecialchars($item['image_url']) ?>" class="item-img" alt="<?= htmlspecialchars($item['name']) ?>" loading="lazy" onerror="this.style.display='none'">
        <?php else: ?>
        <div class="item-img-placeholder"><?= htmlspecialchars($item['cat_name'][0]??'☕') ?></div>
        <?php endif; ?>
        <div class="item-body">
          <div class="item-name"><?= htmlspecialchars($item['name']) ?></div>
          <div class="item-cat"><?= htmlspecialchars($item['cat_name']) ?></div>
          <?php if($item['shelf_location']): ?>
          <div class="item-shelf">📦 <?= htmlspecialchars($item['shelf_location']) ?></div>
          <?php endif; ?>
          <div class="item-price">
            <?= CURRENCY ?><?= $hasSizes ? ' '.number_format($displayPrice,2) : number_format($basePrice,2) ?>
          </div>
        </div>
        <button class="add-btn" onclick="handleAddToCart(this.closest('.item-card'))">
          <?= $hasSizes ? '+ Add (Choose Size)' : '+ Add to Order' ?>
        </button>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- CART + FORM -->
  <div class="cart-panel">
    <div class="cart-box">
      <div class="cart-title">🛒 Your Order <span id="cartCount" style="font-size:.8rem;color:var(--muted);font-family:'DM Sans',sans-serif;font-weight:400"></span></div>
      <div id="cartItems"><div class="cart-empty">No items yet. Pick something delicious.</div></div>
      <div class="cart-total" id="cartTotal" style="display:none">
        <span>Total</span><span id="cartTotalAmt"></span>
      </div>
    </div>

    <div class="cart-box">
      <div style="margin-bottom:1rem">
        <div class="order-type-toggle">
          <button class="ot-btn active" id="btnPickup" onclick="setOrderType('pickup')">🏪 Pickup</button>
          <button class="ot-btn" id="btnDelivery" onclick="setOrderType('delivery')">🛵 Delivery</button>
        </div>
      </div>
      <?php if($error): ?><div class="err-msg">⚠ <?= htmlspecialchars($error) ?></div><?php endif; ?>
      <form method="POST" id="orderForm">
        <input type="hidden" name="place_order" value="1">
        <input type="hidden" name="order_type" id="orderTypeInput" value="pickup">
        <input type="hidden" name="cart_items" id="cartItemsInput">
        <input type="hidden" name="total_amount" id="totalAmountInput">
        <div class="form-group">
          <label>Your Name</label>
          <input type="text" name="customer_name" value="<?= htmlspecialchars($user['name']) ?>" required>
        </div>
        <div class="form-group">
          <label>Phone</label>
          <input type="tel" name="customer_phone" value="<?= htmlspecialchars($user['phone']??'') ?>" placeholder="09xxxxxxxxx" maxlength="11" minlength="11" pattern="[0-9]{11}" title="Phone number must be exactly 11 digits" oninput="this.value=this.value.replace(/\D/g,'').slice(0,11)">
        </div>
        <div class="form-group" id="addressGroup" style="display:none">
          <label>Delivery Address</label>
          <?php if (!empty($userAddresses)): ?>
          <div class="addr-saved-wrap" id="addrSavedWrap">
            <select class="addr-select" id="addrSelect" onchange="onAddressSelect(this.value)">
              <?php foreach ($userAddresses as $ua): ?>
              <option value="<?= htmlspecialchars($ua['address']) ?>" <?= $ua['is_default']?'selected':'' ?>>
                <?= htmlspecialchars($ua['label']) ?>: <?= htmlspecialchars($ua['address']) ?>
              </option>
              <?php endforeach; ?>
              <option value="__custom__">+ Enter a different address…</option>
            </select>
          </div>
          <input type="text" name="delivery_address" id="addressInput"
                 placeholder="Street, Barangay, City"
                 value="<?= htmlspecialchars($defaultAddress) ?>"
                 style="margin-top:.5rem;display:<?= empty($defaultAddress)?'block':'block' ?>">
          <?php else: ?>
          <input type="text" name="delivery_address" id="addressInput" placeholder="Street, Barangay, City">
          <?php endif; ?>
          <div style="margin-top:.5rem;display:flex;align-items:center;gap:.5rem;">
            <button type="button" onclick="openAddrManager()" style="background:none;border:1px solid var(--border);border-radius:50px;padding:.3rem .8rem;font-size:.72rem;color:var(--muted);cursor:pointer;font-family:'DM Sans',sans-serif;transition:all .2s;" onmouseover="this.style.borderColor='var(--caramel)';this.style.color='var(--caramel)'" onmouseout="this.style.borderColor='var(--border)';this.style.color='var(--muted)'">
              📍 Manage Addresses
            </button>
          </div>
        </div>
        <div class="form-group">
          <label>Special Notes</label>
          <textarea name="notes" rows="2" placeholder="Allergies, extra sugar, etc."></textarea>
        </div>
        <button type="button" class="place-btn" id="placeBtn" onclick="submitOrder()" disabled>Place Order →</button>
      </form>
    </div>
  </div>
</div>

<!-- SIZE PICKER MODAL -->
<div class="modal-backdrop" id="sizeModal">
  <div class="size-modal">
    <h3 id="sizeModalTitle">Choose Size</h3>
    <div class="size-opts" id="sizeOpts"></div>
    <div class="size-modal-btns">
      <button class="modal-cancel" onclick="closeSizeModal()">Cancel</button>
      <button class="modal-add" onclick="confirmAddToCart()">Add to Order</button>
    </div>
  </div>
</div>

<?php elseif ($activeTab === 'myorders'): ?>
<div class="orders-tab-wrap">
  <h2 style="font-family:'Cormorant Garamond',serif;font-size:1.8rem;color:var(--cream);margin-bottom:1.5rem">My Orders</h2>
  <?php if (empty($myOrders)): ?>
  <div class="empty-orders"><div>☕</div><p>No orders yet. Go place one!</p><br><a href="order.php" class="btn-solid">Order Now</a></div>
  <?php else: ?>
  <?php
  $statusFlow = ['pending'=>0,'accepted'=>1,'preparing'=>2,'for_delivery'=>3,'ready_pickup'=>3,'completed'=>4];
  foreach ($myOrders as $ord):
    $st = $ord['status'];
    $progress = $statusFlow[$st] ?? -1;
    $isDelivery = $ord['order_type'] === 'delivery';
  ?>
  <div class="order-card">
    <div class="oc-top">
      <div>
        <div class="oc-id">Order #<?= str_pad($ord['id'],5,'0',STR_PAD_LEFT) ?></div>
        <div class="oc-date"><?= date('M j, Y · g:i A', strtotime($ord['created_at'])) ?></div>
      </div>
      <span class="status-badge s-<?= $st ?>"><?= str_replace('_',' ',$st) ?></span>
    </div>
    <div class="oc-items"><?= htmlspecialchars($ord['items_list']) ?></div>

    <?php if ($progress >= 0 && !in_array($st,['cancelled','refund_requested','refunded'])): ?>
    <div class="status-track">
      <?php for($i=0;$i<=4;$i++): ?>
      <div class="st-step <?= $i<$progress?'done':($i==$progress?'active':'') ?>"></div>
      <?php endfor; ?>
    </div>
    <div style="display:flex;justify-content:space-between;font-size:.68rem;color:var(--dim);margin-bottom:.5rem">
      <span>Placed</span><span>Accepted</span><span>Preparing</span>
      <span><?= $isDelivery?'Delivering':'Ready' ?></span><span>Done</span>
    </div>
    <?php endif; ?>

    <div class="oc-meta">
      <span class="oc-total"><?= CURRENCY.number_format($ord['total_amount'],2) ?></span>
      <span class="oc-type"><?= $isDelivery ? '🛵 Delivery' : '🏪 Pickup' ?></span>
      <?php if ($isDelivery && $ord['delivery_address']): ?>
      <span style="font-size:.72rem;color:var(--muted)">📍 <?= htmlspecialchars($ord['delivery_address']) ?></span>
      <?php endif; ?>
      <?php if ($st === 'pending'): ?>
      <a href="order.php?cancel_order=<?= $ord['id'] ?>"
         class="cancel-link"
         onclick="return confirm('Cancel this order?')">✕ Cancel</a>
      <?php endif; ?>
      <?php if ($st === 'completed'): ?>
      <a href="invoice.php?order_id=<?= $ord['id'] ?>" target="_blank"
         style="display:inline-flex;align-items:center;gap:.3rem;font-size:.75rem;font-weight:700;
                color:#0e0b09;background:linear-gradient(135deg,var(--gold),var(--caramel));
                padding:.28rem .8rem;border-radius:50px;text-decoration:none;">
        🧾 Invoice
      </a>
      <a href="order.php?refund_order=<?= $ord['id'] ?>"
         class="refund-link"
         onclick="return confirm('Submit a refund request?')">Request Refund</a>
      <?php endif; ?>
    </div>

    <?php if ($isDelivery && in_array($st, ['accepted','preparing','for_delivery','completed'])): ?>
    <!-- Delivery Tracking Detail -->
    <div class="delivery-track-box" style="margin-top:.9rem;background:<?= $st==='completed'?'rgba(74,222,128,.04)':'rgba(74,222,128,.05)' ?>;border:1px solid <?= $st==='completed'?'rgba(74,222,128,.25)':'rgba(74,222,128,.15)' ?>;border-radius:10px;padding:.9rem 1rem;">
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.7rem;">
        <div style="font-size:.75rem;font-weight:700;color:var(--green);letter-spacing:.07em;text-transform:uppercase;">
          <?= $st==='completed' ? '✅ Delivered' : '🛵 Live Delivery Tracking' ?>
        </div>
        <?php if ($st === 'for_delivery'): ?>
        <div style="display:flex;align-items:center;gap:.35rem;font-size:.7rem;color:var(--green);">
          <span style="width:7px;height:7px;border-radius:50%;background:var(--green);display:inline-block;animation:pulse 1.4s infinite;"></span>
          On the way
        </div>
        <?php endif; ?>
      </div>
      <div class="delivery-steps">
        <?php
        $dSteps = [
          ['key'=>'accepted',     'label'=>'Order Accepted',   'icon'=>'✅', 'desc'=>'Your order has been confirmed by the cafe.'],
          ['key'=>'preparing',    'label'=>'Being Prepared',   'icon'=>'👨‍🍳','desc'=>'Our team is crafting your order right now.'],
          ['key'=>'for_delivery', 'label'=>'Out for Delivery', 'icon'=>'🛵', 'desc'=>'Your order is on its way to you!'],
          ['key'=>'completed',    'label'=>'Delivered',        'icon'=>'🎉', 'desc'=>'Your order has arrived. Enjoy!'],
        ];
        $dFlow = ['accepted'=>0,'preparing'=>1,'for_delivery'=>2,'completed'=>3];
        $curStep = $dFlow[$st] ?? 0;
        foreach ($dSteps as $i => $dStep):
          $done   = $i < $curStep;
          $active = $i === $curStep;
        ?>
        <div style="display:flex;align-items:flex-start;gap:.7rem;padding:.4rem 0;<?= !$done&&!$active?'opacity:.3':'' ?>">
          <div style="width:28px;height:28px;border-radius:50%;flex-shrink:0;display:flex;align-items:center;justify-content:center;font-size:.85rem;
               background:<?= $done?'rgba(196,149,106,.18)':($active?'rgba(74,222,128,.2)':'rgba(255,255,255,.03)') ?>;
               border:1.5px solid <?= $done?'var(--caramel)':($active?'var(--green)':'var(--border)') ?>;">
            <?= $done ? '✓' : $dStep['icon'] ?>
          </div>
          <div style="flex:1;">
            <div style="font-size:.8rem;font-weight:700;color:<?= $done?'var(--caramel)':($active?'var(--green)':'var(--muted)') ?>;">
              <?= $dStep['label'] ?>
            </div>
            <?php if ($active): ?>
            <div style="font-size:.73rem;color:var(--muted);margin-top:.1rem;"><?= $dStep['desc'] ?></div>
            <?php endif; ?>
          </div>
          <?php if ($active && $st !== 'completed'): ?>
          <div style="font-size:.7rem;color:var(--green);font-weight:700;white-space:nowrap;padding-top:2px;">← Now</div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <div style="margin-top:.7rem;padding-top:.6rem;border-top:1px solid rgba(74,222,128,.1);font-size:.73rem;color:var(--muted);">
        <?= $st==='completed' ? 'Delivered to:' : 'Delivering to:' ?> <strong style="color:var(--text)"><?= htmlspecialchars($ord['delivery_address']) ?></strong>
      </div>
    </div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
</div>
<?php elseif ($activeTab === 'addresses'): ?>
<div class="orders-tab-wrap">
  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1.5rem;flex-wrap:wrap;gap:1rem;">
    <h2 style="font-family:'Cormorant Garamond',serif;font-size:1.8rem;color:var(--cream);">📍 My Addresses</h2>
    <button onclick="openAddrManager()" class="btn-solid">+ Add New Address</button>
  </div>
  <?php if (empty($userAddresses)): ?>
  <div class="empty-orders"><div>📍</div><p>No saved addresses yet.</p><br>
    <button onclick="openAddrManager()" class="btn-solid">Add Address</button>
  </div>
  <?php else: ?>
  <div id="addrListPage">
  <?php foreach ($userAddresses as $ua): ?>
  <div class="order-card" id="addrCard-<?= $ua['id'] ?>" style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap;">
    <div style="font-size:1.5rem"><?= $ua['label']==='Home'?'🏠':($ua['label']==='Work'?'🏢':'📍') ?></div>
    <div style="flex:1;min-width:0;">
      <div style="font-weight:700;color:var(--cream);font-size:.9rem;"><?= htmlspecialchars($ua['label']) ?>
        <?php if ($ua['is_default']): ?><span style="font-size:.65rem;font-weight:700;background:rgba(196,149,106,.15);color:var(--caramel);padding:.15rem .5rem;border-radius:50px;margin-left:.4rem;letter-spacing:.06em;text-transform:uppercase;">Default</span><?php endif; ?>
      </div>
      <div style="font-size:.85rem;color:var(--muted);margin-top:.2rem;"><?= htmlspecialchars($ua['address']) ?></div>
    </div>
    <div style="display:flex;gap:.5rem;flex-wrap:wrap;">
      <?php if (!$ua['is_default']): ?>
      <button onclick="setDefault(<?= $ua['id'] ?>)" style="font-size:.72rem;border:1px solid var(--border);background:none;border-radius:50px;padding:.3rem .7rem;color:var(--muted);cursor:pointer;font-family:'DM Sans',sans-serif;transition:all .2s;" onmouseover="this.style.borderColor='var(--caramel)';this.style.color='var(--caramel)'" onmouseout="this.style.borderColor='var(--border)';this.style.color='var(--muted)'">Set Default</button>
      <?php endif; ?>
      <button onclick="editAddr(<?= $ua['id'] ?>, '<?= htmlspecialchars($ua['label'],ENT_QUOTES) ?>', '<?= htmlspecialchars($ua['address'],ENT_QUOTES) ?>')" style="font-size:.72rem;border:1px solid var(--border);background:none;border-radius:50px;padding:.3rem .7rem;color:var(--muted);cursor:pointer;font-family:'DM Sans',sans-serif;transition:all .2s;" onmouseover="this.style.borderColor='var(--gold)';this.style.color='var(--gold)'" onmouseout="this.style.borderColor='var(--border)';this.style.color='var(--muted)'">✎ Edit</button>
      <button onclick="deleteAddr(<?= $ua['id'] ?>)" style="font-size:.72rem;border:1px solid var(--border);background:none;border-radius:50px;padding:.3rem .7rem;color:var(--muted);cursor:pointer;font-family:'DM Sans',sans-serif;transition:all .2s;" onmouseover="this.style.borderColor='var(--red)';this.style.color='var(--red)'" onmouseout="this.style.borderColor='var(--border)';this.style.color='var(--muted)'">✕ Remove</button>
    </div>
  </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<script>
// ── CART STATE ─────────────────────────────────────────────────
// Shared cart key with menu.php — load any items carried over from menu
let cart = [];
let pendingItem = null;
let selectedSize = null;
const CUR = '₱';

// Convert menu.php cart format {id,name,price,img,qty} → order.php format {key,id,name,price,size,qty}
(function loadCartFromStorage() {
  try {
    const stored = JSON.parse(localStorage.getItem('brewCart') || '[]');
    stored.forEach(item => {
      // menu.php items have no size info — treat as 'regular'
      // order.php items already have size and key
      if (item.key) {
        cart.push(item); // already in order.php format
      } else if (item.id != null) {
        const key = item.id + '_regular';
        const existing = cart.find(c => c.key === key);
        if (existing) existing.qty += (item.qty || 1);
        else cart.push({ key, id: item.id, name: item.name, price: parseFloat(item.price) || 0, size: 'regular', qty: item.qty || 1 });
      }
    });
  } catch(e) {}
})();

function handleAddToCart(card) {
  const hasSizes = card.dataset.hasSizes === '1';
  const item = {
    id:    card.dataset.id,
    name:  card.dataset.itemName,
    base:  parseFloat(card.dataset.base),
    small: parseFloat(card.dataset.small)||null,
    medium:parseFloat(card.dataset.medium)||null,
    large: parseFloat(card.dataset.large)||null,
  };
  if (hasSizes) {
    pendingItem = item;
    openSizeModal(item);
  } else {
    addToCart(item.id, item.name, item.base, 'regular');
  }
}

function openSizeModal(item) {
  document.getElementById('sizeModalTitle').textContent = item.name;
  const opts = document.getElementById('sizeOpts');
  opts.innerHTML = '';
  selectedSize = null;
  const sizes = [
    {key:'small', label:'Small (S)', price:item.small},
    {key:'medium',label:'Medium (M)', price:item.medium},
    {key:'large', label:'Large (L)', price:item.large},
  ].filter(s => s.price);
  sizes.forEach(s => {
    const div = document.createElement('div');
    div.className = 'size-opt';
    div.dataset.size = s.key;
    div.dataset.price = s.price;
    div.innerHTML = `<span class="sz-label">${s.label}</span><span class="sz-price">${CUR}${s.price.toFixed(2)}</span>`;
    div.onclick = () => {
      document.querySelectorAll('.size-opt').forEach(o=>o.classList.remove('selected'));
      div.classList.add('selected');
      selectedSize = {key:s.key, price:s.price};
    };
    opts.appendChild(div);
  });
  document.getElementById('sizeModal').classList.add('open');
}

function closeSizeModal() {
  document.getElementById('sizeModal').classList.remove('open');
  pendingItem = null; selectedSize = null;
}

function confirmAddToCart() {
  if (!pendingItem) return;
  if (!selectedSize) { alert('Please choose a size.'); return; }
  addToCart(pendingItem.id, pendingItem.name, selectedSize.price, selectedSize.key);
  closeSizeModal();
}

function addToCart(id, name, price, size) {
  const key = id + '_' + size;
  const existing = cart.find(c => c.key === key);
  if (existing) { existing.qty++; }
  else { cart.push({key, id, name, price, size, qty:1}); }
  renderCart();
}

function changeQty(key, delta) {
  const idx = cart.findIndex(c => c.key === key);
  if (idx === -1) return;
  cart[idx].qty += delta;
  if (cart[idx].qty <= 0) cart.splice(idx, 1);
  renderCart();
}

function renderCart() {
  // Sync back to localStorage so menu.php stays in sync
  localStorage.setItem('brewCart', JSON.stringify(cart.map(c => ({
    id: c.id, name: c.name, price: c.price, img: '', qty: c.qty, size: c.size, key: c.key
  }))));
  const el = document.getElementById('cartItems');
  const total = cart.reduce((s,c)=>s+c.price*c.qty,0);
  document.getElementById('cartCount').textContent = cart.length ? `(${cart.reduce((s,c)=>s+c.qty,0)} items)` : '';
  if (!cart.length) {
    el.innerHTML = '<div class="cart-empty">No items yet. Pick something delicious.</div>';
    document.getElementById('cartTotal').style.display = 'none';
    document.getElementById('placeBtn').disabled = true;
    return;
  }
  el.innerHTML = cart.map(c => `
    <div class="cart-item">
      <div style="flex:1">
        <div class="ci-name">${c.name}</div>
        <div class="ci-size">${c.size !== 'regular' ? c.size.toUpperCase() : ''}</div>
      </div>
      <div class="ci-qty">
        <button class="qty-btn" onclick="changeQty('${c.key}',-1)">−</button>
        <span style="font-size:.85rem;font-weight:600;color:var(--cream);min-width:18px;text-align:center">${c.qty}</span>
        <button class="qty-btn" onclick="changeQty('${c.key}',1)">+</button>
      </div>
      <div class="ci-sub">${CUR}${(c.price*c.qty).toFixed(2)}</div>
    </div>`).join('');
  document.getElementById('cartTotal').style.display = 'flex';
  document.getElementById('cartTotalAmt').textContent = CUR + total.toFixed(2);
  document.getElementById('placeBtn').disabled = false;
}

function submitOrder() {
  if (!cart.length) return;
  const total = cart.reduce((s,c)=>s+c.price*c.qty,0);
  document.getElementById('cartItemsInput').value = JSON.stringify(cart.map(c=>({id:c.id,qty:c.qty,size:c.size,price:c.price})));
  document.getElementById('totalAmountInput').value = total.toFixed(2);
  localStorage.removeItem('brewCart'); // clear shared cart on submit
  document.getElementById('orderForm').submit();
}

// ── ORDER TYPE ──────────────────────────────────────────────────
function setOrderType(type) {
  document.getElementById('orderTypeInput').value = type;
  document.getElementById('btnPickup').classList.toggle('active', type==='pickup');
  document.getElementById('btnDelivery').classList.toggle('active', type==='delivery');
  const ag = document.getElementById('addressGroup');
  const ai = document.getElementById('addressInput');
  ag.style.display = type==='delivery' ? 'block' : 'none';
  ai.required = type==='delivery';
}

// Render on load — picks up cart carried over from menu.php
renderCart();

// ── MENU FILTER / SORT ──────────────────────────────────────────
let activeCat = 'all';
function filterCat(cat, btn) {
  activeCat = cat;
  document.querySelectorAll('.cat-tab').forEach(t=>t.classList.remove('active'));
  btn.classList.add('active');
  filterMenu();
}
function filterMenu() {
  const q = document.getElementById('searchInput').value.toLowerCase();
  const sort = document.getElementById('sortSelect').value;
  const cards = [...document.querySelectorAll('.item-card')];

  // Sort
  const grid = document.getElementById('menuGrid');
  cards.sort((a,b)=>{
    if (sort==='az') return a.dataset.name.localeCompare(b.dataset.name);
    if (sort==='za') return b.dataset.name.localeCompare(a.dataset.name);
    if (sort==='lh') return parseFloat(a.dataset.price)-parseFloat(b.dataset.price);
    if (sort==='hl') return parseFloat(b.dataset.price)-parseFloat(a.dataset.price);
  });
  cards.forEach(c=>grid.appendChild(c));

  // Filter
  cards.forEach(c=>{
    const matchCat = activeCat==='all' || c.dataset.cat===activeCat;
    const matchQ   = !q || c.dataset.name.includes(q);
    c.classList.toggle('hidden', !matchCat||!matchQ);
  });
}
// ── NOTIFICATIONS ───────────────────────────────────────────────
let notifOpen = false;
let notifLoaded = false;

function toggleNotifPanel() {
  notifOpen = !notifOpen;
  document.getElementById('notifPanel').classList.toggle('open', notifOpen);
  document.getElementById('notifOverlay').classList.toggle('open', notifOpen);
  if (notifOpen && !notifLoaded) { loadNotifications(); notifLoaded = true; }
}

function loadNotifications() {
  fetch('order.php', {
    method:'POST',
    headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body: new URLSearchParams({ajax_notif:'fetch'})
  })
  .then(r => r.text())
  .then(text => {
    try {
      const data = JSON.parse(text);
      if (!data.ok) throw new Error('not ok');
      renderNotifications(data.notifications);
      updateBadge(data.unread);
    } catch(e) {
      document.getElementById('notifList').innerHTML = '<div class="notif-empty">Could not load notifications.</div>';
    }
  })
  .catch(()=>{
    document.getElementById('notifList').innerHTML = '<div class="notif-empty">Could not load notifications.</div>';
  });
}

function renderNotifications(notifs) {
  const list = document.getElementById('notifList');
  if (!notifs || !notifs.length) { list.innerHTML = '<div class="notif-empty">✨ You\'re all caught up!</div>'; return; }
  list.innerHTML = notifs.map(n => {
    const isInvoice = n.type === 'invoice';
    const isReservation = n.type === 'reservation_update';
    const icon = isInvoice ? '🧾' : isReservation ? '📅' : n.type === 'order_update' ? '📦' : '📣';
    const timeAgo = formatTimeAgo(n.created_at);
    // Split message into summary + items for invoice display
    let msgHtml = '';
    if (isInvoice && n.message) {
      const parts = n.message.split('\n\n');
      const intro = parts[0] || '';
      const itemsBlock = parts.slice(1, -1).join('\n\n');
      const total = parts[parts.length - 1] || '';
      msgHtml = `<div class="notif-msg">${escHtml(intro)}</div>
        ${itemsBlock ? `<div class="notif-invoice">${escHtml(itemsBlock)}\n\n<strong>${escHtml(total)}</strong></div>` : ''}`;
    } else {
      msgHtml = `<div class="notif-msg">${escHtml(n.message || '')}</div>`;
    }
    // Invoice action button
    const invoiceBtn = (isInvoice && n.order_id)
      ? `<a href="invoice.php?order_id=${n.order_id}" target="_blank"
            onclick="event.stopPropagation(); markRead(${n.id}, document.querySelector('[data-id=\\'${n.id}\\']'));"
            style="display:inline-flex;align-items:center;gap:.4rem;margin-top:.55rem;
                   padding:.42rem 1rem;border-radius:50px;font-size:.75rem;font-weight:700;
                   background:linear-gradient(135deg,#d4a956,#c4956a);color:#0e0b09;
                   text-decoration:none;letter-spacing:.04em;">
           🧾 View &amp; Print Invoice
         </a>`
      : '';
    // Reservation action button
    const reservationBtn = isReservation
      ? `<a href="reservation.php#my-reservations"
            onclick="event.stopPropagation(); markRead(${n.id}, document.querySelector('[data-id=\\'${n.id}\\']'));"
            style="display:inline-flex;align-items:center;gap:.4rem;margin-top:.55rem;
                   padding:.42rem 1rem;border-radius:50px;font-size:.75rem;font-weight:700;
                   background:linear-gradient(135deg,#c4956a,#7a6a54);color:#0e0b09;
                   text-decoration:none;letter-spacing:.04em;">
           📅 View My Reservations
         </a>`
      : '';
    return `<div class="notif-item ${n.is_read == '0' ? 'unread' : ''}" data-id="${n.id}" onclick="markRead(${n.id}, this)">
      <span class="notif-dot"></span>
      <span class="notif-icon">${icon}</span>
      <div class="notif-body">
        <div class="notif-title">${escHtml(n.title)}</div>
        ${msgHtml}
        ${invoiceBtn}
        ${reservationBtn}
        <div class="notif-time">${timeAgo}</div>
      </div>
    </div>`;
  }).join('');
}

function markRead(id, el) {
  if (el && el.classList.contains('unread')) {
    el.classList.remove('unread');
    el.querySelector('.notif-dot').style.display = 'none';
    fetch('order.php', {
      method:'POST',
      headers:{'Content-Type':'application/x-www-form-urlencoded'},
      body: new URLSearchParams({ajax_notif:'mark_read', id})
    }).then(r=>r.json()).then(data => {
      if (data.ok) {
        const badge = document.getElementById('notifBadge');
        const curr = parseInt(badge.textContent) || 0;
        const next = Math.max(0, curr - 1);
        updateBadge(next);
      }
    });
  }
}

function markAllRead() {
  fetch('order.php', {
    method:'POST',
    headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body: new URLSearchParams({ajax_notif:'mark_read', id:0})
  }).then(r=>r.json()).then(data => {
    if (data.ok) {
      document.querySelectorAll('.notif-item.unread').forEach(el => {
        el.classList.remove('unread');
        el.querySelector('.notif-dot').style.display = 'none';
      });
      updateBadge(0);
    }
  });
}

function updateBadge(count) {
  const badge = document.getElementById('notifBadge');
  badge.textContent = count;
  badge.style.display = count > 0 ? 'flex' : 'none';
}

function escHtml(s) {
  return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function formatTimeAgo(ts) {
  if (!ts) return '';
  const d = new Date(ts.replace(' ','T'));
  const diff = Math.floor((Date.now() - d) / 1000);
  if (diff < 60) return 'Just now';
  if (diff < 3600) return Math.floor(diff/60) + 'm ago';
  if (diff < 86400) return Math.floor(diff/3600) + 'h ago';
  return Math.floor(diff/86400) + 'd ago';
}

// Poll for new notifications every 60 seconds while page is open
setInterval(() => {
  fetch('order.php', {
    method:'POST',
    headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body: new URLSearchParams({ajax_notif:'fetch'})
  })
  .then(r => r.text())
  .then(text => {
    try {
      const data = JSON.parse(text);
      if (!data.ok) return;
      updateBadge(data.unread);
      if (notifOpen) { renderNotifications(data.notifications); }
    } catch(e) { /* ignore polling errors */ }
  })
  .catch(() => {});
}, 60000);

// ── AUTO-REFRESH for My Orders tab when deliveries are in progress ──
<?php
$hasActiveDelivery = false;
foreach ($myOrders as $ord) {
  if ($ord['order_type']==='delivery' && in_array($ord['status'],['accepted','preparing','for_delivery'])) {
    $hasActiveDelivery = true; break;
  }
}
?>
<?php if ($activeTab === 'myorders' && $hasActiveDelivery): ?>
(function() {
  // Reload page every 30s so delivery tracking status stays current
  let refreshTimer = setTimeout(function doRefresh() {
    // Only reload if the tab is visible (don't waste resources in background)
    if (!document.hidden) {
      window.location.href = 'order.php?tab=myorders';
    } else {
      refreshTimer = setTimeout(doRefresh, 30000);
    }
  }, 30000);
  // Show a subtle "live" indicator in the page title
  let titleBase = document.title;
  let dots = 0;
  setInterval(() => {
    dots = (dots + 1) % 4;
    document.title = titleBase + ' · live' + '.'.repeat(dots);
  }, 800);
})();
<?php endif; ?>
</script>

<!-- ADDRESS MANAGER MODAL -->
<div class="addr-modal-backdrop" id="addrModal">
  <div class="addr-modal">
    <h3 id="addrModalTitle">📍 Add New Address</h3>
    <div class="addr-form-row">
      <div class="addr-label-group">
        <label style="display:block;font-size:.7rem;font-weight:600;letter-spacing:.12em;text-transform:uppercase;color:var(--muted);margin-bottom:.35rem;">Label</label>
        <select class="addr-label-select" id="addrLabelInput">
          <option>Home</option>
          <option>Work</option>
          <option>School</option>
          <option>Other</option>
        </select>
      </div>
      <div style="flex:1">
        <div class="form-group" style="margin-bottom:0">
          <label>Full Address</label>
          <input type="text" id="addrTextInput" placeholder="Street, Barangay, City" style="width:100%;padding:.75rem .9rem;background:var(--card2);border:1.5px solid var(--border);border-radius:10px;font-family:'DM Sans',sans-serif;font-size:.85rem;color:var(--cream);outline:none;transition:border .2s;" onfocus="this.style.borderColor='var(--caramel)'" onblur="this.style.borderColor='var(--border)'">
        </div>
      </div>
    </div>
    <label style="display:flex;align-items:center;gap:.5rem;cursor:pointer;font-size:.83rem;color:var(--text);margin-bottom:.7rem;margin-top:.5rem;">
      <input type="checkbox" id="addrIsDefault" style="accent-color:var(--caramel)"> Set as default delivery address
    </label>
    <div id="addrModalErr" style="display:none;background:rgba(248,113,113,.1);border:1px solid rgba(248,113,113,.25);color:var(--red);padding:.6rem .8rem;border-radius:8px;font-size:.82rem;margin-bottom:.8rem;"></div>
    <input type="hidden" id="addrEditId" value="">
    <div class="addr-modal-btns">
      <button class="modal-cancel" onclick="closeAddrManager()">Cancel</button>
      <button class="modal-add" onclick="saveAddress()">Save Address</button>
    </div>
  </div>
</div>

<script>
// ── ADDRESS MANAGER ─────────────────────────────────────────────
function openAddrManager(editId, editLabel, editAddr) {
  document.getElementById('addrModal').classList.add('open');
  document.getElementById('addrEditId').value = editId || '';
  document.getElementById('addrModalTitle').textContent = editId ? '✎ Edit Address' : '📍 Add New Address';
  document.getElementById('addrLabelInput').value = editLabel || 'Home';
  document.getElementById('addrTextInput').value  = editAddr  || '';
  document.getElementById('addrIsDefault').checked = false;
  document.getElementById('addrModalErr').style.display = 'none';
}
function closeAddrManager() {
  document.getElementById('addrModal').classList.remove('open');
}
function editAddr(id, label, addr) { openAddrManager(id, label, addr); }

function saveAddress() {
  const editId  = document.getElementById('addrEditId').value;
  const label   = document.getElementById('addrLabelInput').value;
  const address = document.getElementById('addrTextInput').value.trim();
  const isDef   = document.getElementById('addrIsDefault').checked ? '1' : '0';
  const errEl   = document.getElementById('addrModalErr');
  if (!address) { errEl.textContent='Please enter an address.'; errEl.style.display='block'; return; }
  const body = new URLSearchParams({
    ajax_address: editId ? 'edit' : 'add',
    label, address,
    ...(editId ? {address_id: editId} : {is_default: isDef})
  });
  fetch('order.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body})
  .then(r=>r.json()).then(data => {
    if (data.ok) { closeAddrManager(); location.reload(); }
    else { errEl.textContent = data.msg || 'Failed to save address.'; errEl.style.display='block'; }
  }).catch(()=>{ errEl.textContent='Network error.'; errEl.style.display='block'; });
}

function setDefault(id) {
  fetch('order.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body: new URLSearchParams({ajax_address:'set_default', address_id:id})
  }).then(r=>r.json()).then(d=>{ if(d.ok) location.reload(); });
}

function deleteAddr(id) {
  if (!confirm('Remove this address?')) return;
  fetch('order.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body: new URLSearchParams({ajax_address:'delete', address_id:id})
  }).then(r=>r.json()).then(d=>{ if(d.ok) location.reload(); });
}

function onAddressSelect(val) {
  const input = document.getElementById('addressInput');
  if (val === '__custom__') { input.value = ''; input.focus(); }
  else { input.value = val; }
}
// ── END ADDRESS MANAGER ─────────────────────────────────────────
</script>
