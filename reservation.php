<?php
require_once 'config.php';
requireLogin();
$user = currentUser();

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

// ── Notification AJAX (proxied from order.php logic) ────────────
if (isset($_POST['ajax_notif'])) {
    @ob_end_clean(); ob_start();
    header('Content-Type: application/json');
    $db  = getDB();
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!$uid) { ob_end_clean(); echo json_encode(['ok'=>false]); $db->close(); exit; }
    if ($_POST['ajax_notif'] === 'fetch') {
        $res  = $db->query("SELECT * FROM notifications WHERE user_id=$uid ORDER BY created_at DESC LIMIT 30");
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
    } else { ob_end_clean(); echo json_encode(['ok'=>false]); }
    $db->close(); exit;
}

// ── Cancel reservation ──────────────────────────────────────────
if (isset($_GET['cancel_res']) && is_numeric($_GET['cancel_res'])) {
    $db  = getDB();
    $rid = (int)$_GET['cancel_res'];
    $uid = (int)$_SESSION['user_id'];
    $db->query("UPDATE reservations SET status='cancelled' WHERE id=$rid AND user_id=$uid AND status='pending'");
    $db->close();
    header('Location: reservation.php#my-reservations'); exit;
}

$success = false;
$error   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['make_reservation'])) {
    $db    = getDB();
    $uid   = (int)$_SESSION['user_id'];
    $name  = $db->real_escape_string(trim($_POST['customer_name'] ?? ''));
    $email = $db->real_escape_string($user['email']);
    $phone = $db->real_escape_string(trim($_POST['customer_phone'] ?? $user['phone'] ?? ''));
    $size  = (int)($_POST['party_size'] ?? 2);
    $date  = $db->real_escape_string($_POST['reservation_date'] ?? '');
    $time  = $db->real_escape_string($_POST['reservation_time'] ?? '');
    $notes = $db->real_escape_string(trim($_POST['notes'] ?? ''));

    if (!$name || !$date || !$time)               $error = 'Please fill in all required fields.';
    elseif (!empty($phone) && (strlen(preg_replace('/\D/','',$phone)) !== 11)) $error = 'Phone number must be exactly 11 digits.';
    elseif (strtotime($date) < strtotime('today')) $error = 'Please select a future date.';
    else {
        $db->query("INSERT INTO reservations (user_id,customer_name,customer_email,customer_phone,party_size,reservation_date,reservation_time,notes)
                    VALUES ($uid,'$name','$email','$phone',$size,'$date','$time','$notes')");
        $rid = $db->insert_id;
        // Push confirmation notification
        $resId   = str_pad($rid, 5, '0', STR_PAD_LEFT);
        $resDate = date('F j, Y', strtotime($date));
        $resTime = date('g:i A',  strtotime($time));
        $ntitle  = $db->real_escape_string("Reservation #$resId Received 📅");
        $nmsg    = $db->real_escape_string("We got your request for $size " . ($size == 1 ? 'person' : 'people') . " on $resDate at $resTime. We'll confirm shortly!");
        $db->query("INSERT INTO notifications (user_id,type,title,message,order_id,is_read,created_at)
                    VALUES ($uid,'reservation_update','$ntitle','$nmsg',NULL,0,NOW())");
        $success = true;
    }
    $db->close();
}

// ── Fetch data ──────────────────────────────────────────────────
$db  = getDB();
$uid = (int)$_SESSION['user_id'];

$myReservations = safeQuery($db,
    "SELECT * FROM reservations WHERE user_id=$uid ORDER BY reservation_date DESC, reservation_time DESC LIMIT 30"
);

$_notifRow   = safeQueryOne($db, "SELECT COUNT(*) as c FROM notifications WHERE user_id=$uid AND is_read=0");
$unreadNotif = (int)($_notifRow['c'] ?? 0);

$db->close();

$activeTab = $_GET['tab'] ?? (isset($_GET['cancel_res']) ? 'my' : 'book');
if (isset($_GET['cancel_res'])) $activeTab = 'my';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reserve a Table — Cafe & Sync</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,600;1,400&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
:root{--bg:#0E0B09;--surface:#141009;--card:#18140F;--card2:#1E1A14;--border:rgba(196,149,106,.15);--border2:rgba(196,149,106,.08);--caramel:#C4956A;--gold:#D4A956;--cream:#F5ECD7;--text:#D0BFA5;--muted:#7A6A54;--dim:#3D3020;--red:#F87171;--green:#4ADE80;--yellow:#FCD34D;--blue:#7DD3FC;--radius:14px;--shadow:0 8px 40px rgba(0,0,0,.4);}
*{margin:0;padding:0;box-sizing:border-box;}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;}

/* NAV */
nav{position:sticky;top:0;z-index:500;display:flex;align-items:center;justify-content:space-between;padding:0 5%;height:66px;background:rgba(14,11,9,.95);backdrop-filter:blur(14px);border-bottom:1px solid var(--border);}
.nav-logo{font-family:'Cormorant Garamond',serif;font-size:1.6rem;color:var(--gold);text-decoration:none;}
.nav-logo em{color:var(--caramel);font-style:italic;}
.nav-right{display:flex;align-items:center;gap:1.2rem;}
.nav-link{color:var(--text);text-decoration:none;font-size:.82rem;font-weight:500;text-transform:uppercase;letter-spacing:.05em;transition:color .2s;}
.nav-link:hover{color:var(--gold);}
.nav-user{font-size:.8rem;color:var(--muted);}
.nav-user strong{color:var(--caramel);}
.logout-btn{font-size:.78rem;color:var(--muted);text-decoration:none;border:1px solid var(--border);padding:.3rem .8rem;border-radius:50px;transition:all .2s;}
.logout-btn:hover{border-color:var(--red);color:var(--red);}

/* NOTIF BELL */
.notif-bell{position:relative;background:none;border:1px solid var(--border);border-radius:50px;padding:.3rem .7rem;font-size:1rem;cursor:pointer;color:var(--cream);transition:all .2s;display:flex;align-items:center;gap:.3rem;}
.notif-bell:hover{border-color:var(--gold);color:var(--gold);}
.notif-badge{position:absolute;top:-6px;right:-6px;background:var(--red);color:#fff;font-size:.6rem;font-weight:700;border-radius:50%;min-width:18px;height:18px;display:flex;align-items:center;justify-content:center;padding:0 3px;line-height:1;}

/* NOTIF PANEL */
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
.notif-time{font-size:.68rem;color:var(--muted);margin-top:.3rem;}

/* TABS */
.page-tabs{display:flex;border-bottom:1px solid var(--border);background:var(--surface);padding:0 5%;}
.page-tab{padding:1rem 1.5rem;font-size:.83rem;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:var(--muted);cursor:pointer;border-bottom:2px solid transparent;transition:all .2s;text-decoration:none;display:inline-block;}
.page-tab.active{color:var(--gold);border-bottom-color:var(--gold);}

/* HERO */
.hero{background:linear-gradient(135deg,#0E0B09,#2A1805);padding:3.5rem 5% 2rem;text-align:center;position:relative;overflow:hidden;border-bottom:1px solid var(--border);}
.hero::before{content:'';position:absolute;inset:0;background:url('https://images.unsplash.com/photo-1501339847302-ac426a4a7cbb?w=1200') center/cover;opacity:.07;}
.hero>*{position:relative;}
.hero-tag{font-size:.65rem;letter-spacing:.3em;text-transform:uppercase;color:var(--caramel);margin-bottom:.7rem;}
.hero h1{font-family:'Cormorant Garamond',serif;font-size:clamp(2rem,5vw,2.8rem);color:var(--cream);}
.hero h1 em{color:var(--gold);font-style:italic;}
.hero p{color:var(--muted);margin-top:.4rem;font-size:.88rem;}

/* BOOK TAB LAYOUT */
.layout{display:grid;grid-template-columns:1fr 1.1fr;gap:2.5rem;padding:3rem 5%;max-width:1100px;margin:0 auto;}
@media(max-width:800px){.layout{grid-template-columns:1fr;}}
.info h2{font-family:'Cormorant Garamond',serif;font-size:1.8rem;color:var(--cream);margin-bottom:.8rem;}
.info h2 em{color:var(--caramel);font-style:italic;}
.info p{color:var(--muted);line-height:1.7;margin-bottom:1.5rem;font-size:.88rem;}
.info-item{display:flex;gap:.8rem;align-items:flex-start;margin-bottom:.9rem;font-size:.85rem;color:var(--muted);}
.info-item .ic{font-size:1.1rem;flex-shrink:0;margin-top:1px;}
.info-img{width:100%;height:220px;object-fit:cover;border-radius:var(--radius);margin-top:1.5rem;border:1px solid var(--border);}

/* FORM CARD */
.form-card{background:var(--card);border:1px solid var(--border);border-radius:var(--radius);padding:2.2rem;box-shadow:var(--shadow);}
.form-title{font-family:'Cormorant Garamond',serif;font-size:1.4rem;color:var(--cream);margin-bottom:1.4rem;}
.fg{margin-bottom:1rem;}
.fg label{display:block;font-size:.68rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:var(--muted);margin-bottom:.35rem;}
.fg input,.fg select,.fg textarea{width:100%;padding:.8rem .9rem;background:rgba(255,255,255,.04);border:1.5px solid var(--border);border-radius:10px;font-family:'DM Sans',sans-serif;font-size:.88rem;color:var(--cream);outline:none;transition:border .2s;resize:vertical;}
.fg input:focus,.fg select:focus,.fg textarea:focus{border-color:var(--caramel);}
.fg input::placeholder,.fg textarea::placeholder{color:var(--muted);}
.fg select option{background:var(--card);color:var(--cream);}
.fg-row{display:grid;grid-template-columns:1fr 1fr;gap:.7rem;}
.err{background:rgba(248,113,113,.08);border:1px solid rgba(248,113,113,.2);color:var(--red);padding:.7rem 1rem;border-radius:8px;font-size:.82rem;margin-bottom:1rem;}
.submit-btn{width:100%;padding:1rem;background:var(--caramel);color:#0E0B09;border:none;border-radius:50px;font-family:'DM Sans',sans-serif;font-weight:700;font-size:.95rem;cursor:pointer;transition:all .25s;margin-top:.3rem;}
.submit-btn:hover{background:var(--gold);transform:translateY(-1px);}
.success-box{padding:2rem;text-align:center;}
.success-box div:first-child{font-size:3rem;margin-bottom:.8rem;}
.success-box h3{font-family:'Cormorant Garamond',serif;font-size:1.6rem;color:var(--cream);margin-bottom:.5rem;}
.success-box p{color:var(--muted);font-size:.88rem;line-height:1.6;}
.btn-action{display:inline-block;margin-top:1rem;padding:.65rem 1.4rem;border-radius:50px;font-weight:700;font-size:.83rem;text-decoration:none;cursor:pointer;border:none;font-family:'DM Sans',sans-serif;transition:all .2s;}
.btn-solid{background:var(--caramel);color:#0E0B09;}
.btn-solid:hover{background:var(--gold);}
.btn-ghost{background:none;border:1px solid var(--border);color:var(--text);}
.btn-ghost:hover{border-color:var(--caramel);color:var(--caramel);}

/* MY RESERVATIONS TAB */
.my-wrap{padding:2.5rem 5%;max-width:900px;margin:0 auto;}
.my-wrap h2{font-family:'Cormorant Garamond',serif;font-size:1.6rem;color:var(--cream);margin-bottom:1.5rem;}
.res-card{background:var(--card);border:1px solid var(--border);border-radius:var(--radius);padding:1.4rem;margin-bottom:1rem;transition:border .2s;}
.res-card:hover{border-color:rgba(196,149,106,.3);}
.rc-top{display:flex;align-items:flex-start;justify-content:space-between;gap:1rem;margin-bottom:.6rem;}
.rc-id{font-family:'Cormorant Garamond',serif;font-size:1.05rem;color:var(--cream);}
.rc-date{font-size:.82rem;color:var(--muted);margin-top:.15rem;}
.rc-detail{font-size:.84rem;color:var(--text);margin-bottom:.5rem;line-height:1.5;}
.rc-meta{display:flex;align-items:center;gap:.8rem;flex-wrap:wrap;}
.rc-type{font-size:.72rem;text-transform:uppercase;letter-spacing:.1em;color:var(--muted);}
.status-badge{padding:.25rem .7rem;border-radius:50px;font-size:.72rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase;}
.s-pending{background:rgba(252,211,77,.1);color:var(--yellow);}
.s-confirmed{background:rgba(74,222,128,.1);color:var(--green);}
.s-cancelled{background:rgba(248,113,113,.08);color:var(--red);}
.cancel-link{font-size:.75rem;color:var(--red);text-decoration:none;opacity:.7;transition:opacity .2s;}
.cancel-link:hover{opacity:1;}
.notes-text{font-size:.78rem;color:var(--muted);font-style:italic;margin-top:.3rem;}
.empty-res{text-align:center;padding:4rem 2rem;color:var(--muted);}
.empty-res div{font-size:3rem;margin-bottom:1rem;}

/* STATUS TRACK */
.status-track{display:flex;align-items:center;gap:0;margin:.6rem 0;}
.st-step{flex:1;height:4px;background:var(--dim);transition:background .4s;}
.st-step.done{background:var(--caramel);}
.st-step.active{background:var(--gold);}

footer{background:rgba(14,11,9,.9);border-top:1px solid var(--border);text-align:center;padding:1.5rem;font-size:.8rem;color:var(--muted);margin-top:2rem;}
footer a{color:var(--caramel);text-decoration:none;}
</style>
</head>
<body>
<nav>
  <a href="index.php" class="nav-logo">Cafe <em>&</em> Sync</a>
  <div class="nav-right">
    <a href="index.php" class="nav-link">Home</a>
    <a href="order.php" class="nav-link">Order</a>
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

<div class="hero">
  <div class="hero-tag">Cafe & Sync</div>
  <h1>Reserve a <em>Table</em></h1>
  <p>Secure your perfect spot — we'll confirm within the hour</p>
</div>

<!-- TABS -->
<div class="page-tabs">
  <a href="reservation.php?tab=book" class="page-tab <?= $activeTab==='book'?'active':'' ?>">📅 Book a Table</a>
  <a href="reservation.php?tab=my" class="page-tab <?= $activeTab==='my'?'active':'' ?>" id="my-reservations">
    📋 My Reservations
    <?php $pending = array_filter($myReservations, fn($r)=>$r['status']==='pending'); ?>
    <?php if(count($pending)): ?><span style="margin-left:.4rem;background:var(--caramel);color:#0e0b09;border-radius:50px;font-size:.65rem;padding:.1rem .5rem;font-weight:700;"><?= count($pending) ?></span><?php endif; ?>
  </a>
</div>

<?php if($activeTab === 'book'): ?>
<!-- ── BOOK TAB ─────────────────────────────── -->
<div class="layout">
  <div class="info">
    <h2>Plan Your <em>Visit</em></h2>
    <p>Whether it's a quiet study session, a business meeting, or a celebration with friends — we have the perfect spot for you.</p>
    <div class="info-item"><span class="ic">📍</span><span>6 Boles Fairmont Subdivision, Quezon City, Philippines, 1127</span></div>
    <div class="info-item"><span class="ic">📞</span><span>+63 9579595651</span></div>
    <div class="info-item"><span class="ic">✉️</span><span>WeLove@CafeSync.ph</span></div>
    <div class="info-item"><span class="ic">🕐</span><span>Mon–Fri: 7:00 AM – 9:00 PM<br>Sat–Sun: 8:00 AM – 10:00 PM</span></div>
    <div class="info-item"><span class="ic">💡</span><span>Tables are held for 30 minutes past the scheduled time.</span></div>
    <img src="CAF.jpg" alt="Café interior" class="info-img">
  </div>

  <div class="form-card">
    <div class="form-title">📅 Make a Reservation</div>
    <?php if($success): ?>
    <div class="success-box">
      <div>🎉</div>
      <h3>Reservation Requested!</h3>
      <p>We'll confirm your table shortly.<br>You'll get a notification right here when it's confirmed.</p>
      <div style="display:flex;gap:.7rem;justify-content:center;flex-wrap:wrap;margin-top:1.2rem;">
        <a href="reservation.php?tab=my" class="btn-action btn-solid">View My Reservations →</a>
        <a href="reservation.php?tab=book" class="btn-action btn-ghost">Book Another</a>
      </div>
    </div>
    <?php else: ?>
    <?php if($error): ?><div class="err">⚠ <?= htmlspecialchars($error) ?></div><?php endif; ?>
    <form method="POST">
      <input type="hidden" name="make_reservation" value="1">
      <div class="fg">
        <label>Full Name *</label>
        <input type="text" name="customer_name" required value="<?= htmlspecialchars($user['name']) ?>">
      </div>
      <div class="fg-row">
        <div class="fg">
          <label>Phone</label>
          <input type="tel" name="customer_phone" placeholder="09xxxxxxxxx" maxlength="11" minlength="11" pattern="[0-9]{11}" title="Phone number must be exactly 11 digits" oninput="this.value=this.value.replace(/\D/g,'').slice(0,11)" value="<?= htmlspecialchars($user['phone']??'') ?>">
        </div>
        <div class="fg">
          <label>Party Size</label>
          <select name="party_size">
            <?php for($i=1;$i<=12;$i++): ?>
            <option value="<?=$i?>"><?=$i?> <?=$i==1?'Person':'People'?></option>
            <?php endfor; ?>
          </select>
        </div>
      </div>
      <div class="fg-row">
        <div class="fg">
          <label>Date *</label>
          <input type="date" name="reservation_date" required min="<?= date('Y-m-d') ?>">
        </div>
        <div class="fg">
          <label>Time *</label>
          <input type="time" name="reservation_time" required min="07:00" max="21:00">
        </div>
      </div>
      <div class="fg">
        <label>Special Requests</label>
        <textarea name="notes" rows="3" placeholder="Birthday, dietary needs, seating preference…"></textarea>
      </div>
      <button type="submit" class="submit-btn">Confirm Reservation →</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php else: ?>
<!-- ── MY RESERVATIONS TAB ─────────────────── -->
<div class="my-wrap" id="my-reservations">
  <h2>My Reservations</h2>
  <?php if(empty($myReservations)): ?>
  <div class="empty-res">
    <div>📅</div>
    <p style="font-size:.95rem;margin-bottom:.5rem">No reservations yet</p>
    <p style="font-size:.83rem">Book a table and your reservations will appear here.</p>
    <a href="reservation.php?tab=book" class="btn-action btn-solid" style="margin-top:1.2rem;display:inline-block">Book a Table →</a>
  </div>
  <?php else: ?>
  <?php foreach($myReservations as $res):
    $statusClass = 's-' . $res['status'];
    $resLabel    = ucfirst($res['status']);
    $resId       = str_pad($res['id'], 5, '0', STR_PAD_LEFT);
    $steps       = ['pending'=>0,'confirmed'=>1,'cancelled'=>-1];
    $step        = $steps[$res['status']] ?? 0;
  ?>
  <div class="res-card">
    <div class="rc-top">
      <div>
        <div class="rc-id">Reservation #<?= $resId ?></div>
        <div class="rc-date">Booked <?= date('M j, Y', strtotime($res['created_at'])) ?></div>
      </div>
      <span class="status-badge <?= $statusClass ?>"><?= $resLabel ?></span>
    </div>

    <?php if($res['status'] !== 'cancelled'): ?>
    <div class="status-track">
      <div class="st-step <?= $step>=0?'done':'' ?>"></div>
      <div class="st-step <?= $step>=1?'active':'' ?>"></div>
    </div>
    <?php endif; ?>

    <div class="rc-detail">
      📅 <strong><?= date('F j, Y', strtotime($res['reservation_date'])) ?></strong>
      at <strong><?= date('g:i A', strtotime($res['reservation_time'])) ?></strong>
      &nbsp;·&nbsp; 👥 <?= $res['party_size'] ?> <?= $res['party_size']==1?'person':'people' ?>
    </div>
    <?php if(!empty($res['notes'])): ?>
    <div class="notes-text">💬 <?= htmlspecialchars($res['notes']) ?></div>
    <?php endif; ?>
    <div class="rc-meta" style="margin-top:.7rem">
      <?php if($res['status']==='pending'): ?>
      <a href="reservation.php?cancel_res=<?= $res['id'] ?>"
         class="cancel-link"
         onclick="return confirm('Cancel this reservation?')">✕ Cancel</a>
      <?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
</div>
<?php endif; ?>

<footer>
  <p>© <?= date('Y') ?> Cafe & Sync · <a href="index.php">Home</a> · <a href="order.php">Order</a> · Made with ☕ in Fairview</p>
</footer>

<script>
// ── NOTIFICATIONS ────────────────────────────────────────────────
let notifOpen  = false;
let notifLoaded = false;

function toggleNotifPanel() {
  notifOpen = !notifOpen;
  document.getElementById('notifPanel').classList.toggle('open', notifOpen);
  document.getElementById('notifOverlay').classList.toggle('open', notifOpen);
  if (notifOpen && !notifLoaded) { loadNotifications(); notifLoaded = true; }
}

function loadNotifications() {
  fetch('reservation.php', {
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
  .catch(() => {
    document.getElementById('notifList').innerHTML = '<div class="notif-empty">Could not load notifications.</div>';
  });
}

function renderNotifications(notifs) {
  const list = document.getElementById('notifList');
  if (!notifs || !notifs.length) { list.innerHTML = '<div class="notif-empty">✨ You\'re all caught up!</div>'; return; }
  list.innerHTML = notifs.map(n => {
    const isInvoice     = n.type === 'invoice';
    const isReservation = n.type === 'reservation_update';
    const icon = isInvoice ? '🧾' : isReservation ? '📅' : n.type === 'order_update' ? '📦' : '📣';
    const timeAgo = formatTimeAgo(n.created_at);
    const msgHtml = `<div class="notif-msg">${escHtml(n.message || '')}</div>`;
    const actionBtn = isReservation
      ? `<a href="reservation.php?tab=my#my-reservations"
            onclick="event.stopPropagation(); markRead(${n.id}, document.querySelector('[data-id=\\'${n.id}\\']'));"
            style="display:inline-flex;align-items:center;gap:.4rem;margin-top:.55rem;
                   padding:.42rem 1rem;border-radius:50px;font-size:.75rem;font-weight:700;
                   background:linear-gradient(135deg,#c4956a,#7a6a54);color:#0e0b09;
                   text-decoration:none;letter-spacing:.04em;">
           📅 View My Reservations
         </a>` : '';
    const invoiceBtn = (isInvoice && n.order_id)
      ? `<a href="invoice.php?order_id=${n.order_id}" target="_blank"
            onclick="event.stopPropagation(); markRead(${n.id}, document.querySelector('[data-id=\\'${n.id}\\']'));"
            style="display:inline-flex;align-items:center;gap:.4rem;margin-top:.55rem;
                   padding:.42rem 1rem;border-radius:50px;font-size:.75rem;font-weight:700;
                   background:linear-gradient(135deg,#d4a956,#c4956a);color:#0e0b09;
                   text-decoration:none;letter-spacing:.04em;">
           🧾 View &amp; Print Invoice
         </a>` : '';
    return `<div class="notif-item ${n.is_read == '0' ? 'unread' : ''}" data-id="${n.id}" onclick="markRead(${n.id}, this)">
      <span class="notif-dot"></span>
      <span class="notif-icon">${icon}</span>
      <div class="notif-body">
        <div class="notif-title">${escHtml(n.title)}</div>
        ${msgHtml}
        ${actionBtn}${invoiceBtn}
        <div class="notif-time">${timeAgo}</div>
      </div>
    </div>`;
  }).join('');
}

function markRead(id, el) {
  if (el && el.classList.contains('unread')) {
    el.classList.remove('unread');
    el.querySelector('.notif-dot').style.display = 'none';
    fetch('reservation.php', {
      method:'POST',
      headers:{'Content-Type':'application/x-www-form-urlencoded'},
      body: new URLSearchParams({ajax_notif:'mark_read', id})
    }).then(r=>r.json()).then(data => {
      if (data.ok) {
        const badge = document.getElementById('notifBadge');
        const next  = Math.max(0, (parseInt(badge.textContent)||0) - 1);
        updateBadge(next);
      }
    });
  }
}

function markAllRead() {
  fetch('reservation.php', {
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
  const d    = new Date(ts.replace(' ','T'));
  const diff = Math.floor((Date.now() - d) / 1000);
  if (diff < 60)    return 'Just now';
  if (diff < 3600)  return Math.floor(diff/60) + 'm ago';
  if (diff < 86400) return Math.floor(diff/3600) + 'h ago';
  return Math.floor(diff/86400) + 'd ago';
}

// Poll every 60s
setInterval(() => {
  fetch('reservation.php', {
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
      if (notifOpen) renderNotifications(data.notifications);
    } catch(e) {}
  }).catch(()=>{});
}, 60000);
</script>
</body>
</html>
