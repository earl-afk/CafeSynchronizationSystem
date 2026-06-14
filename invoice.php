<?php
// Session must start BEFORE config.php reads $_SESSION
if (session_status() === PHP_SESSION_NONE) session_start();
require_once 'config.php';

// Allow admin OR the order's own logged-in customer
$isAdmin = isset($_SESSION['admin']) && $_SESSION['admin'];
$isUser  = !empty($_SESSION['user_id']);
if (!$isAdmin && !$isUser) {
    header('Location: login.php?redirect=' . urlencode($_SERVER['REQUEST_URI']));
    exit;
}

$oid = (int)($_GET['order_id'] ?? 0);
if (!$oid) { echo 'Invalid order ID.'; exit; }

$db  = getDB();
$uid = (int)($_SESSION['user_id'] ?? 0);

// Admins see any order; customers only their own
$ownerClause = $isAdmin ? '' : "AND o.user_id = $uid";
$order = null;
$_res = $db->query("SELECT * FROM orders WHERE id = $oid $ownerClause LIMIT 1");
if ($_res) $order = $_res->fetch_assoc();

if (!$order) {
    $db->close();
    echo '<p style="font-family:sans-serif;padding:2rem">Order not found or access denied. <a href="order.php?tab=myorders">Go back</a></p>';
    exit;
}

$_itemsRes = $db->query(
    "SELECT oi.*, m.name AS item_name
     FROM order_items oi
     JOIN menu_items m ON oi.menu_item_id = m.id
     WHERE oi.order_id = $oid
     ORDER BY oi.id"
);
$items = ($_itemsRes) ? $_itemsRes->fetch_all(MYSQLI_ASSOC) : [];
$db->close();

$orderNo    = str_pad($oid, 5, '0', STR_PAD_LEFT);
$orderDate  = date('F j, Y',  strtotime($order['created_at']));
$orderTime  = date('g:i A',   strtotime($order['created_at']));
$printDate  = date('F j, Y \a\t g:i A');
$subtotal   = array_sum(array_column($items, 'subtotal'));
$total      = floatval($order['total_amount']);
$isDelivery = $order['order_type'] === 'delivery';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Invoice #<?= $orderNo ?> CafeSync Cafe</title>
<style>
/* ── RESET ─────────────────────────── */
*, *::before, *::after { margin:0; padding:0; box-sizing:border-box; }
html { font-size: 13px; }
body {
  font-family: 'Calibri', 'Segoe UI', Arial, sans-serif;
  background: #d0d0d0;
  color: #1a1a1a;
  min-height: 100vh;
  padding: 1.2rem;
  display: flex;
  flex-direction: column;
  align-items: center;
}

/* ── ACTION BAR (screen only) ───────── */
.action-bar {
  width: 100%;
  max-width: 860px;
  display: flex;
  gap: .5rem;
  justify-content: flex-end;
  margin-bottom: .7rem;
  flex-wrap: wrap;
}
.btn {
  font-size: .8rem;
  padding: .42rem 1rem;
  border-radius: 3px;
  cursor: pointer;
  font-family: inherit;
  font-weight: 600;
  text-decoration: none;
  border: 1px solid;
  transition: all .15s;
}
.btn-back  { background:#fff; color:#444; border-color:#aaa; }
.btn-back:hover { background:#f0f0f0; }
.btn-print { background:#1c6ea4; color:#fff; border-color:#155a8a; }
.btn-print:hover { background:#155a8a; }

/* ── SHEET ──────────────────────────── */
.sheet {
  width: 100%;
  max-width: 860px;
  background: #fff;
  box-shadow: 0 4px 20px rgba(0,0,0,.22);
  border: 1px solid #bbb;
}

/* ── EXCEL TABLE ────────────────────── */
table.xl {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
}
table.xl td, table.xl th {
  border: 1px solid #c8c8c8;
  padding: 3px 7px;
  vertical-align: middle;
  font-size: .9rem;
  line-height: 1.35;
}

/* column widths */
table.xl col.gutter  { width: 4%; }
table.xl col.b       { width: 16%; }
table.xl col.c       { width: 14%; }
table.xl col.d       { width: 13%; }
table.xl col.e       { width: 13%; }
table.xl col.f       { width: 14%; }
table.xl col.g       { width: 10%; }
table.xl col.h       { width: 13%; }
table.xl col.amt     { width: 13%; }

/* cell colours */
.xl-navy  { background:#1c3f6e; color:#fff; }
.xl-blue  { background:#2a6099; color:#fff; }
.xl-lblue { background:#dce8f5; }
.xl-llblue{ background:#eef4fb; }
.xl-grey  { background:#f2f2f2; color:#555; }
.xl-white { background:#fff; }
.xl-stripe{ background:#f7fbff; }
.xl-green { background:#e8f5e9; color:#1b5e20; }
.xl-yellow{ background:#fffde7; color:#4e3b00; }
.xl-total { background:#dce8f5; }
.xl-grand { background:#1c3f6e; color:#fff; }
.xl-foot  { background:#1c3f6e; color:#90caf9; }

/* text helpers */
.ta-c { text-align:center; }
.ta-r { text-align:right; }
.bold { font-weight:700; }
.mono { font-family:'Courier New',Courier,monospace; }
.small{ font-size:.75rem; }
.xsmall{font-size:.68rem; color:#888; }
.italic{font-style:italic;}

/* row heights */
.rh-xl { height:50px; }
.rh-lg { height:34px; }
.rh-md { height:26px; }
.rh-sm { height:18px; }
.rh-xs { height:12px; }

/* transparent border helpers */
.nb   { border-color:transparent !important; }
.nb-t { border-top-color:transparent !important; }
.nb-b { border-bottom-color:transparent !important; }
.nb-l { border-left-color:transparent !important; }
.nb-r { border-right-color:transparent !important; }

/* thick separator */
.sep td { border-top: 2px solid #1c3f6e !important; height:3px; padding:0; }

/* ── PRINT ───────────────────────────── */
@media print {
  body { background:#fff; padding:0; margin:0; }
  .action-bar { display:none !important; }
  .sheet { box-shadow:none; border:none; max-width:100%; width:100%; }
  @page { size:A4; margin:10mm 12mm 14mm 12mm; }
  table.xl td, table.xl th {
    -webkit-print-color-adjust:exact;
    print-color-adjust:exact;
  }
}
</style>
</head>
<body>

<!-- ACTION BAR -->
<div class="action-bar">
  <?php if ($isAdmin): ?>
    <a href="order.php" class="btn btn-back">← My Orders</a>
  <?php else: ?>
    <a href="order.php?tab=myorders" class="btn btn-back">← My Orders</a>
  <?php endif; ?>
  <button class="btn btn-print" onclick="window.print()">🖨&nbsp; Print / Save PDF</button>
</div>

<!-- SHEET -->
<div class="sheet">
<table class="xl">
<colgroup>
  <col class="gutter">
  <col class="b"><col class="c"><col class="d"><col class="e">
  <col class="f"><col class="g"><col class="h"><col class="amt">
</colgroup>

<!-- ═══ HEADER ═══ -->
<tr class="rh-xl">
  <td class="xl-navy nb" rowspan="3"></td>
  <td class="xl-navy nb-r nb-b bold" colspan="4"
      style="font-size:1.55rem;letter-spacing:.04em;padding-left:12px;">
    ☕ &nbsp;CafeSync Cafe
  </td>
  <td class="xl-navy nb-l nb-b ta-c" colspan="4" rowspan="3"
      style="vertical-align:middle;">
    <div style="font-size:1rem;font-weight:700;color:#90caf9;letter-spacing:.08em;">
      OFFICIAL RECEIPT
    </div>
    <div class="mono" style="font-size:.9rem;color:#fff;margin-top:5px;letter-spacing:.06em;">
      Invoice&nbsp;#<?= $orderNo ?>
    </div>
  </td>
</tr>
<tr class="rh-sm">
  <td class="xl-navy nb-r nb-t nb-b xsmall" colspan="4" style="padding-left:12px;color:#aac8e8;">
    6 Boles Fairmont Subdivision, Quezon City, Philippines 1127
  </td>
</tr>
<tr class="rh-sm">
  <td class="xl-navy nb-r nb-t xsmall" colspan="4" style="padding-left:12px;color:#aac8e8;">
    +63 957 959 5651 &nbsp;·&nbsp; WeLove@CafeSync.ph
  </td>
</tr>

<!-- spacer -->
<tr class="rh-xs"><td class="nb" colspan="9"></td></tr>

<!-- ═══ INFO SECTION HEADER ═══ -->
<tr class="rh-md">
  <td class="xl-grey nb-r ta-c xsmall"></td>
  <td class="xl-lblue bold small" colspan="2" style="letter-spacing:.06em;text-transform:uppercase;">Invoice Details</td>
  <td class="xl-white nb" colspan="2"></td>
  <td class="xl-lblue bold small" colspan="2" style="letter-spacing:.06em;text-transform:uppercase;">Billed To</td>
  <td class="xl-white nb" colspan="2"></td>
</tr>

<!-- row 1 -->
<tr class="rh-md">
  <td class="xl-grey nb-r ta-c xsmall">1</td>
  <td class="xl-grey small bold">Invoice No.</td>
  <td class="xl-white mono bold">#<?= $orderNo ?></td>
  <td class="nb xl-white" colspan="2"></td>
  <td class="xl-grey small bold">Name</td>
  <td class="xl-white bold" colspan="3"><?= htmlspecialchars($order['customer_name']) ?></td>
</tr>

<!-- row 2 -->
<tr class="rh-md">
  <td class="xl-grey nb-r ta-c xsmall">2</td>
  <td class="xl-grey small bold">Date</td>
  <td class="xl-white small"><?= $orderDate ?></td>
  <td class="nb xl-white" colspan="2"></td>
  <td class="xl-grey small bold">Email</td>
  <td class="xl-white small" colspan="3"><?= htmlspecialchars($order['customer_email'] ?? '—') ?></td>
</tr>

<!-- row 3 -->
<tr class="rh-md">
  <td class="xl-grey nb-r ta-c xsmall">3</td>
  <td class="xl-grey small bold">Time</td>
  <td class="xl-white small"><?= $orderTime ?></td>
  <td class="nb xl-white" colspan="2"></td>
  <td class="xl-grey small bold">Phone</td>
  <td class="xl-white small" colspan="3"><?= htmlspecialchars($order['customer_phone'] ?: '—') ?></td>
</tr>

<!-- row 4 -->
<tr class="rh-md">
  <td class="xl-grey nb-r ta-c xsmall">4</td>
  <td class="xl-grey small bold">Order Type</td>
  <td class="xl-white small"><?= $isDelivery ? '🛵 Delivery' : '🏪 Pickup' ?></td>
  <td class="nb xl-white" colspan="2"></td>
  <td class="xl-grey small bold"><?= $isDelivery ? 'Delivery Addr.' : 'Pickup' ?></td>
  <td class="xl-white" colspan="3" style="font-size:.78rem;">
    <?= htmlspecialchars($order['delivery_address'] ?: ($isDelivery ? '—' : 'In-store pickup')) ?>
  </td>
</tr>

<!-- row 5 -->
<tr class="rh-md">
  <td class="xl-grey nb-r ta-c xsmall">5</td>
  <td class="xl-grey small bold">Status</td>
  <td class="xl-green bold small"><?= strtoupper(str_replace('_',' ',$order['status'])) ?></td>
  <td class="nb xl-white" colspan="2"></td>
  <td class="xl-grey small bold">Printed</td>
  <td class="xl-white xsmall" colspan="3"><?= $printDate ?></td>
</tr>

<!-- spacer -->
<tr class="rh-xs"><td class="nb" colspan="9"></td></tr>

<!-- ═══ ITEMS TABLE HEADER ═══ -->
<tr class="sep"><td colspan="9"></td></tr>
<tr class="rh-lg">
  <td class="xl-navy nb-r ta-c xsmall" style="color:#ccc;">#</td>
  <td class="xl-navy ta-c bold" colspan="4"
      style="font-size:.78rem;text-transform:uppercase;letter-spacing:.1em;">
    Item Description
  </td>
  <td class="xl-navy ta-c bold" style="font-size:.78rem;text-transform:uppercase;letter-spacing:.08em;">
    Size
  </td>
  <td class="xl-navy ta-c bold" style="font-size:.78rem;text-transform:uppercase;letter-spacing:.08em;">
    Qty
  </td>
  <td class="xl-navy ta-r bold" style="font-size:.78rem;text-transform:uppercase;letter-spacing:.08em;">
    Unit Price
  </td>
  <td class="xl-navy ta-r bold" style="font-size:.78rem;text-transform:uppercase;letter-spacing:.08em;">
    Subtotal
  </td>
</tr>

<!-- ═══ LINE ITEMS ═══ -->
<?php foreach ($items as $i => $item):
  $bg = ($i % 2 === 0) ? 'xl-white' : 'xl-stripe';
?>
<tr class="rh-md">
  <td class="xl-grey nb-r ta-c xsmall mono"><?= $i + 1 ?></td>
  <td class="<?= $bg ?> bold" colspan="4" style="padding-left:10px;">
    <?= htmlspecialchars($item['item_name']) ?>
  </td>
  <td class="<?= $bg ?> ta-c small">
    <?= $item['size'] === 'regular' ? '—' : ucfirst($item['size']) ?>
  </td>
  <td class="<?= $bg ?> ta-c mono bold"><?= (int)$item['quantity'] ?></td>
  <td class="<?= $bg ?> ta-r mono">₱<?= number_format($item['unit_price'], 2) ?></td>
  <td class="<?= $bg ?> ta-r mono bold">₱<?= number_format($item['subtotal'], 2) ?></td>
</tr>
<?php endforeach; ?>

<!-- filler rows for clean grid look -->
<?php
$fill = max(0, 7 - count($items));
for ($f = 0; $f < $fill; $f++):
?>
<tr class="rh-md">
  <td class="xl-grey nb-r ta-c xsmall mono dim"><?= count($items) + $f + 1 ?></td>
  <td class="xl-white nb" colspan="4">&nbsp;</td>
  <td class="xl-white nb"></td>
  <td class="xl-white nb"></td>
  <td class="xl-white nb"></td>
  <td class="xl-white nb"></td>
</tr>
<?php endfor; ?>

<!-- ═══ TOTALS ═══ -->
<tr class="sep"><td colspan="9"></td></tr>

<tr class="rh-md">
  <td class="xl-grey nb-r xsmall"></td>
  <td class="nb xl-white" colspan="4"></td>
  <td class="xl-llblue ta-r bold small" colspan="3">Subtotal</td>
  <td class="xl-white ta-r mono bold">₱<?= number_format($subtotal, 2) ?></td>
</tr>

<tr class="rh-md">
  <td class="xl-grey nb-r xsmall"></td>
  <td class="nb xl-white" colspan="4"></td>
  <td class="xl-llblue ta-r bold small" colspan="3">Service Charge</td>
  <td class="xl-white ta-r mono">₱0.00</td>
</tr>

<tr class="rh-md">
  <td class="xl-grey nb-r xsmall"></td>
  <td class="nb xl-white" colspan="4"></td>
  <td class="xl-llblue ta-r bold small" colspan="3">VAT (Inclusive)</td>
  <td class="xl-white ta-r xsmall" style="color:#888;">Included</td>
</tr>

<tr class="rh-md">
  <td class="xl-grey nb-r xsmall"></td>
  <td class="nb xl-white" colspan="4"></td>
  <td class="xl-llblue ta-r bold small" colspan="3">Payment Method</td>
  <td class="xl-white ta-r small">Cash on <?= $isDelivery ? 'Delivery' : 'Pickup' ?></td>
</tr>

<!-- GRAND TOTAL -->
<tr style="height:36px;">
  <td class="xl-grand nb-r xsmall"></td>
  <td class="xl-green bold ta-c small" colspan="4" style="letter-spacing:.05em;">
    ✅ &nbsp;PAYMENT CONFIRMED
  </td>
  <td class="xl-grand ta-r bold" colspan="3" style="font-size:.95rem;letter-spacing:.05em;">
    TOTAL PAID
  </td>
  <td class="xl-grand ta-r mono" style="font-size:1.1rem;font-weight:700;">
    ₱<?= number_format($total, 2) ?>
  </td>
</tr>

<!-- spacer -->
<tr class="rh-xs"><td class="nb" colspan="9"></td></tr>

<!-- ═══ ORDER NOTES ═══ -->
<?php if (!empty($order['notes'])): ?>
<tr class="rh-md">
  <td class="xl-grey nb-r xsmall"></td>
  <td class="xl-grey bold xsmall" style="text-transform:uppercase;letter-spacing:.1em;">Notes</td>
  <td class="xl-yellow italic small" colspan="7"><?= htmlspecialchars($order['notes']) ?></td>
</tr>
<tr class="rh-xs"><td class="nb" colspan="9"></td></tr>
<?php endif; ?>

<!-- ═══ SIGNATURE ROW ═══ -->
<tr class="sep"><td colspan="9"></td></tr>

<tr style="height:64px;">
  <td class="xl-grey nb-r xsmall"></td>
  <td colspan="3" style="vertical-align:bottom;padding-bottom:6px;border-right:none;">
    <div class="xsmall" style="margin-bottom:26px;color:#888;">Customer received by:</div>
    <div style="border-top:1px solid #999;padding-top:3px;" class="xsmall" style="color:#888;">
      Signature &amp; Date
    </div>
  </td>
  <td style="border-left:none;border-right:none;" colspan="2"></td>
  <td colspan="3" style="vertical-align:bottom;padding-bottom:6px;border-left:none;">
    <div class="xsmall" style="margin-bottom:26px;color:#888;">Issued &amp; confirmed by:</div>
    <div style="border-top:1px solid #999;padding-top:3px;" class="xsmall" style="color:#888;">
      Authorized Signatory &amp; Cashier Stamp
    </div>
  </td>
</tr>

<!-- ═══ FOOTER ═══ -->
<tr style="height:28px;">
  <td class="xl-foot nb-r"></td>
  <td class="xl-foot ta-c" colspan="8"
      style="font-size:.7rem;letter-spacing:.06em;">
    Thank you for visiting CafeSync Cafe &nbsp;·&nbsp;
    This is your official receipt — please keep for your records. &nbsp;·&nbsp;
    Concerns? Email WeLove@CafeSync.ph &nbsp;·&nbsp; Mon–Fri 7AM–9PM
  </td>
</tr>

</table>
</div><!-- /.sheet -->
</body>
</html>
