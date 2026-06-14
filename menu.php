<?php
require_once 'config.php';
$db = getDB();

function safeQuery(mysqli $db, string $sql): array {
    $res = $db->query($sql);
    if (!$res || $res === true) return [];
    return $res->fetch_all(MYSQLI_ASSOC);
}

$selectedCat = isset($_GET['cat']) ? (int)$_GET['cat'] : 0;
$search = isset($_GET['q']) ? $db->real_escape_string($_GET['q']) : '';

// Fetch categories
$categories = safeQuery($db, "SELECT * FROM categories ORDER BY id");

// Fetch menu items
$where = "WHERE m.is_available = 1";
if($selectedCat > 0) $where .= " AND m.category_id = $selectedCat";
if($search) $where .= " AND (m.name LIKE '%$search%' OR m.description LIKE '%$search%')";

$menuItems = safeQuery($db, "SELECT m.*, c.name as cat_name FROM menu_items_view m JOIN categories c ON m.category_id = c.id $where ORDER BY m.category_id, m.name");

$db->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Menu — Cafe & Sync.</title>
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
  :root {
    --espresso:#1a0a00; --roast:#2d1200; --brown:#6b3a2a; --caramel:#c47d3e;
    --cream:#f5efe6; --foam:#fdf8f2; --gold:#d4a956; --text:#2d1a0e;
    --muted:#8b6a5a; --white:#fff; --shadow:0 8px 40px rgba(26,10,0,.12);
    --radius:16px;
  }
  * { margin:0; padding:0; box-sizing:border-box; }
  body { font-family:'Jost',sans-serif; background:var(--foam); color:var(--text); }
  nav {
    position:sticky; top:0; z-index:999; display:flex; align-items:center;
    justify-content:space-between; padding:0 5%; height:72px;
    background:rgba(26,10,0,.96); backdrop-filter:blur(12px);
    border-bottom:1px solid rgba(212,169,86,.2);
  }
  .nav-logo { font-family:'Playfair Display',serif; font-size:1.7rem; color:var(--gold); text-decoration:none; }
  .nav-logo span { font-style:italic; color:var(--caramel); }
  .nav-links { display:flex; gap:2rem; list-style:none; }
  .nav-links a { color:var(--cream); text-decoration:none; font-size:.9rem; font-weight:500; letter-spacing:.5px; text-transform:uppercase; transition:color .3s; }
  .nav-links a:hover, .nav-links a.active { color:var(--gold); }
  .nav-cart { cursor:pointer; color:var(--cream); font-size:1.3rem; position:relative; }
  .cart-badge { position:absolute; top:-6px; right:-8px; background:var(--gold); color:var(--espresso); font-size:.6rem; font-weight:700; border-radius:50%; width:18px; height:18px; display:flex; align-items:center; justify-content:center; }

  /* HERO */
  .page-hero {
    background:linear-gradient(135deg,var(--roast) 0%,#5c2a10 100%);
    padding:6rem 5% 4rem; text-align:center; color:var(--cream);
    position:relative; overflow:hidden;
  }
  .page-hero::before {
    content:''; position:absolute; inset:0;
    background:url('https://images.unsplash.com/photo-1501339847302-ac426a4a7cbb?w=1200') center/cover;
    opacity:.12;
  }
  .page-hero > * { position:relative; }
  .page-hero h1 { font-family:'Playfair Display',serif; font-size:clamp(2rem,5vw,3.5rem); color:var(--gold); }
  .page-hero p { color:rgba(245,239,230,.7); margin-top:.8rem; font-size:1rem; }

  /* SEARCH & FILTER */
  .filter-bar {
    background:var(--white); padding:2rem 5%; position:sticky; top:72px;
    z-index:99; box-shadow:0 2px 20px rgba(0,0,0,.08);
    border-bottom:1px solid rgba(107,58,42,.08);
  }
  .search-row { display:flex; gap:1rem; margin-bottom:1.5rem; }
  .search-input {
    flex:1; padding:.8rem 1.4rem; border:2px solid rgba(107,58,42,.2);
    border-radius:50px; font-family:'Jost',sans-serif; font-size:.9rem;
    color:var(--text); background:var(--foam); outline:none; transition:border .3s;
  }
  .search-input:focus { border-color:var(--caramel); }
  .search-btn {
    padding:.8rem 1.8rem; background:var(--espresso); color:var(--gold);
    border:none; border-radius:50px; cursor:pointer; font-family:'Jost',sans-serif;
    font-weight:600; font-size:.85rem; letter-spacing:.5px; transition:all .3s;
  }
  .search-btn:hover { background:var(--brown); }
  .cat-filters { display:flex; gap:.8rem; flex-wrap:wrap; }
  .cat-btn {
    padding:.5rem 1.3rem; border-radius:50px; border:2px solid rgba(107,58,42,.2);
    background:none; cursor:pointer; font-family:'Jost',sans-serif; font-size:.85rem;
    color:var(--muted); font-weight:500; transition:all .3s; text-decoration:none;
    display:inline-block;
  }
  .cat-btn:hover { border-color:var(--caramel); color:var(--caramel); }
  .cat-btn.active { background:var(--espresso); color:var(--gold); border-color:var(--espresso); }

  /* MENU GRID */
  .menu-section { padding:3rem 5%; }
  .results-info { color:var(--muted); font-size:.85rem; margin-bottom:1.5rem; }
  .menu-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(270px,1fr)); gap:1.8rem; }
  .menu-card { background:var(--white); border-radius:var(--radius); overflow:hidden; box-shadow:var(--shadow); transition:all .3s; border:1px solid rgba(107,58,42,.06); }
  .menu-card:hover { transform:translateY(-5px); box-shadow:0 20px 50px rgba(26,10,0,.18); }
  .card-img-wrap { overflow:hidden; position:relative; }
  .card-img { width:100%; height:190px; object-fit:cover; display:block; transition:transform .5s; }
  .menu-card:hover .card-img { transform:scale(1.05); }
  .card-badge { position:absolute; top:12px; right:12px; background:var(--gold); color:var(--espresso); font-size:.62rem; letter-spacing:1px; text-transform:uppercase; padding:.28rem .65rem; border-radius:50px; font-weight:700; }
  .card-body { padding:1.3rem; }
  .card-category { font-size:.68rem; letter-spacing:2px; text-transform:uppercase; color:var(--caramel); font-weight:600; margin-bottom:.4rem; }
  .card-name { font-family:'Playfair Display',serif; font-size:1.15rem; color:var(--espresso); margin-bottom:.4rem; font-weight:700; }
  .card-desc { font-size:.82rem; color:var(--muted); line-height:1.5; margin-bottom:1rem; }
  .card-footer { display:flex; align-items:center; justify-content:space-between; }
  .card-price { font-family:'Playfair Display',serif; font-size:1.35rem; color:var(--brown); font-weight:700; }
  .add-btn { background:var(--espresso); color:var(--gold); border:none; width:36px; height:36px; border-radius:50%; font-size:1.2rem; cursor:pointer; display:flex; align-items:center; justify-content:center; transition:all .3s; }
  .add-btn:hover { background:var(--gold); color:var(--espresso); transform:rotate(90deg); }
  .no-results { text-align:center; padding:5rem 2rem; color:var(--muted); }
  .no-results .icon { font-size:4rem; display:block; margin-bottom:1rem; }

  /* CART DRAWER */
  .overlay { position:fixed; inset:0; background:rgba(0,0,0,.6); z-index:1000; opacity:0; visibility:hidden; transition:all .3s; }
  .overlay.open { opacity:1; visibility:visible; }
  .cart-drawer { position:fixed; top:0; right:-420px; width:420px; height:100vh; background:var(--foam); z-index:1001; transition:right .4s cubic-bezier(.4,0,.2,1); display:flex; flex-direction:column; box-shadow:-10px 0 40px rgba(0,0,0,.2); max-width:100vw; }
  .cart-drawer.open { right:0; }
  .cart-header { padding:1.5rem 1.8rem; background:var(--espresso); color:var(--cream); display:flex; align-items:center; justify-content:space-between; }
  .cart-header h2 { font-family:'Playfair Display',serif; font-size:1.4rem; color:var(--gold); }
  .close-btn { background:none; border:none; color:var(--cream); font-size:1.5rem; cursor:pointer; }
  .cart-items { flex:1; overflow-y:auto; padding:1.5rem; }
  .cart-empty { text-align:center; padding:4rem 2rem; color:var(--muted); }
  .cart-item { display:flex; gap:1rem; padding:1rem; background:var(--white); border-radius:12px; margin-bottom:1rem; box-shadow:0 2px 10px rgba(0,0,0,.06); align-items:center; }
  .cart-item-img { width:60px; height:60px; border-radius:8px; object-fit:cover; flex-shrink:0; }
  .cart-item-info { flex:1; }
  .cart-item-name { font-weight:600; font-size:.9rem; color:var(--espresso); }
  .cart-item-price { color:var(--caramel); font-weight:600; font-size:.85rem; }
  .cart-item-qty { display:flex; align-items:center; gap:.5rem; margin-top:.4rem; }
  .qty-btn { width:24px; height:24px; border-radius:50%; border:1px solid var(--caramel); background:none; color:var(--brown); cursor:pointer; font-size:.85rem; display:flex; align-items:center; justify-content:center; transition:all .2s; }
  .qty-btn:hover { background:var(--caramel); color:var(--white); }
  .qty-num { font-weight:600; font-size:.9rem; min-width:20px; text-align:center; }
  .remove-btn { background:none; border:none; color:var(--muted); cursor:pointer; font-size:1.1rem; transition:color .2s; }
  .remove-btn:hover { color:#c0392b; }
  .cart-footer { padding:1.5rem 1.8rem; background:var(--white); border-top:1px solid rgba(107,58,42,.1); }
  .cart-total { display:flex; justify-content:space-between; align-items:center; margin-bottom:1.2rem; }
  .cart-total span:first-child { font-weight:600; color:var(--muted); text-transform:uppercase; letter-spacing:1px; font-size:.8rem; }
  .cart-total span:last-child { font-family:'Playfair Display',serif; font-size:1.5rem; color:var(--espresso); font-weight:700; }
  .checkout-btn { width:100%; padding:1rem; background:var(--espresso); color:var(--gold); border:none; border-radius:50px; font-family:'Jost',sans-serif; font-weight:700; font-size:.9rem; letter-spacing:1px; text-transform:uppercase; cursor:pointer; transition:all .3s; }
  .checkout-btn:hover { background:var(--brown); }
  .toast { position:fixed; bottom:2rem; left:50%; transform:translateX(-50%) translateY(100px); background:var(--espresso); color:var(--cream); padding:1rem 2rem; border-radius:50px; box-shadow:0 8px 30px rgba(0,0,0,.3); z-index:9999; transition:transform .4s; font-size:.9rem; font-weight:500; border:1px solid rgba(212,169,86,.3); display:flex; align-items:center; gap:.6rem; }
  .toast.show { transform:translateX(-50%) translateY(0); }

  /* SIZE MODAL */
  .modal-backdrop { position:fixed; inset:0; background:rgba(0,0,0,.7); z-index:2000; display:none; align-items:center; justify-content:center; padding:1rem; }
  .modal-backdrop.open { display:flex; }
  .size-modal { background:var(--white); border-radius:var(--radius); padding:2rem; width:100%; max-width:340px; box-shadow:0 20px 60px rgba(0,0,0,.3); }
  .size-modal h3 { font-family:'Playfair Display',serif; font-size:1.3rem; color:var(--espresso); margin-bottom:1.2rem; }
  .size-opts { display:flex; flex-direction:column; gap:.6rem; margin-bottom:1.2rem; }
  .size-opt { display:flex; align-items:center; justify-content:space-between; padding:.75rem 1rem; border:2px solid rgba(107,58,42,.15); border-radius:10px; cursor:pointer; transition:all .2s; }
  .size-opt.selected, .size-opt:hover { border-color:var(--caramel); background:rgba(196,125,62,.06); }
  .size-opt .sz-label { font-size:.9rem; font-weight:600; color:var(--text); }
  .size-opt .sz-price { font-size:.92rem; font-weight:700; color:var(--brown); font-family:'Playfair Display',serif; }
  .size-modal-btns { display:flex; gap:.6rem; }
  .modal-cancel { flex:1; padding:.75rem; background:none; border:2px solid rgba(107,58,42,.2); border-radius:50px; color:var(--muted); font-family:'Jost',sans-serif; font-weight:600; cursor:pointer; transition:all .2s; }
  .modal-cancel:hover { border-color:#c0392b; color:#c0392b; }
  .modal-add { flex:2; padding:.75rem; background:var(--espresso); border:none; border-radius:50px; color:var(--gold); font-family:'Jost',sans-serif; font-weight:700; cursor:pointer; transition:all .2s; }
  .modal-add:hover { background:var(--brown); }

  footer { background:var(--espresso); color:var(--cream); text-align:center; padding:2rem; font-size:.85rem; border-top:1px solid rgba(212,169,86,.2); }
  footer a { color:var(--gold); text-decoration:none; }
</style>
</head>
<body>
<nav>
  <a href="index.php" class="nav-logo">Cafe <span>&</span> Sync.</a>
  <ul class="nav-links">
    <li><a href="index.php">Home</a></li>
    <li><a href="menu.php" class="active">Menu</a></li>
    <li><a href="reservation.php">Reserve</a></li>
    <li><a href="contact.php">Contact</a></li>
  </ul>
  <div class="nav-cart" onclick="toggleCart()">🛒<span class="cart-badge" id="cartBadge">0</span></div>
</nav>

<div class="page-hero">
  <p style="font-size:.75rem;letter-spacing:4px;text-transform:uppercase;color:var(--gold);margin-bottom:.8rem">Crafted with Passion</p>
  <h1>Our Full <em>Menu</em></h1>
  <p>Every item made fresh, every order with care</p>
</div>

<div class="filter-bar">
  <form method="GET" action="menu.php">
    <?php if($selectedCat > 0): ?><input type="hidden" name="cat" value="<?= $selectedCat ?>"><?php endif; ?>
    <div class="search-row">
      <input type="text" name="q" class="search-input" placeholder="Search drinks, pastries..." value="<?= htmlspecialchars($search) ?>">
      <button type="submit" class="search-btn">🔍 Search</button>
      <?php if($search || $selectedCat): ?>
        <a href="menu.php" class="search-btn" style="text-decoration:none;background:var(--muted)">✕ Clear</a>
      <?php endif; ?>
    </div>
  </form>
  <div class="cat-filters">
    <a href="menu.php" class="cat-btn <?= $selectedCat===0&&!$search?'active':'' ?>">☕ All Items</a>
    <?php foreach($categories as $c): ?>
      <a href="menu.php?cat=<?= $c['id'] ?><?= $search?"&q=".urlencode($search):'' ?>" class="cat-btn <?= $selectedCat==$c['id']?'active':'' ?>"><?= $c['icon'] ?> <?= $c['name'] ?></a>
    <?php endforeach; ?>
  </div>
</div>

<div class="menu-section">
  <p class="results-info">
    Showing <strong><?= count($menuItems) ?></strong> item<?= count($menuItems)!=1?'s':'' ?>
    <?php if($search): ?> for "<strong><?= htmlspecialchars($search) ?></strong>"<?php endif; ?>
    <?php if($selectedCat > 0): ?>
      in <strong><?php foreach($categories as $c) if($c['id']==$selectedCat) echo $c['name']; ?></strong>
    <?php endif; ?>
  </p>

  <?php if(empty($menuItems)): ?>
    <div class="no-results">
      <span class="icon">😔</span>
      <h3>No items found</h3>
      <p>Try a different search or browse all categories</p>
      <a href="menu.php" style="display:inline-block;margin-top:1rem;color:var(--caramel)">← View all items</a>
    </div>
  <?php else: ?>
  <div class="menu-grid">
    <?php foreach($menuItems as $item): ?>
    <div class="menu-card">
      <div class="card-img-wrap">
        <img src="<?= $item['image_url'] ?>" alt="<?= $item['name'] ?>" class="card-img" loading="lazy">
        <?php if($item['is_featured']): ?><span class="card-badge">⭐ Featured</span><?php endif; ?>
      </div>
      <div class="card-body">
        <p class="card-category"><?= $item['cat_name'] ?></p>
        <h3 class="card-name"><?= $item['name'] ?></h3>
        <p class="card-desc"><?= $item['description'] ?></p>
        <div class="card-footer">
          <span class="card-price"><?= CURRENCY ?><?= number_format($item['price']??0,2) ?></span>
          <button class="add-btn" onclick="handleAddToCart(<?= $item['id'] ?>,'<?= addslashes($item['name']) ?>',<?= $item['price']??0 ?>,'<?= $item['image_url'] ?>',<?= floatval($item['price_small']??0) ?>,<?= floatval($item['price_medium']??0) ?>,<?= floatval($item['price_large']??0) ?>)" title="Add to cart">+</button>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<footer>
  <p>© 2026 Cafe & Sync. · <a href="index.php">Home</a> · <a href="order.php">Order Online</a> · Made with ☕ in Fairview</p>
</footer>

<div class="modal-backdrop" id="sizeModal">
  <div class="size-modal">
    <h3 id="sizeModalTitle"></h3>
    <div class="size-opts" id="sizeOpts"></div>
    <div class="size-modal-btns">
      <button class="modal-cancel" onclick="closeSizeModal()">Cancel</button>
      <button class="modal-add" onclick="confirmAddToCart()">Add to Cart</button>
    </div>
  </div>
</div>

<div class="overlay" id="overlay" onclick="toggleCart()"></div>
<div class="cart-drawer" id="cartDrawer">
  <div class="cart-header"><h2>Your Order 🛒</h2><button class="close-btn" onclick="toggleCart()">✕</button></div>
  <div class="cart-items" id="cartItems"></div>
  <div class="cart-footer">
    <div class="cart-total"><span>Total</span><span id="cartTotal">₱0.00</span></div>
    <button class="checkout-btn" onclick="window.location.href='order.php'">Checkout →</button>
  </div>
</div>
<div class="toast" id="toast"><span style="color:var(--gold)">✓</span><span id="toastMsg"></span></div>

<script>
let cart = JSON.parse(localStorage.getItem('brewCart')||'[]');
let pendingItem = null;
let selectedSize = null;

function handleAddToCart(id, name, basePrice, img, small, medium, large) {
  const hasSizes = small > 0 || medium > 0 || large > 0;
  if (hasSizes) {
    pendingItem = {id, name, img, base: basePrice, small: small||null, medium: medium||null, large: large||null};
    openSizeModal(pendingItem);
  } else {
    addToCart(id, name, basePrice, img, 'regular');
  }
}

function openSizeModal(item) {
  document.getElementById('sizeModalTitle').textContent = item.name;
  const opts = document.getElementById('sizeOpts');
  opts.innerHTML = '';
  selectedSize = null;
  const sizes = [
    {key:'small',  label:'Small (S)',  price: item.small},
    {key:'medium', label:'Medium (M)', price: item.medium},
    {key:'large',  label:'Large (L)',  price: item.large},
  ].filter(s => s.price);
  sizes.forEach(s => {
    const div = document.createElement('div');
    div.className = 'size-opt';
    div.dataset.size = s.key;
    div.innerHTML = `<span class="sz-label">${s.label}</span><span class="sz-price">₱${s.price.toFixed(2)}</span>`;
    div.onclick = () => {
      document.querySelectorAll('.size-opt').forEach(o => o.classList.remove('selected'));
      div.classList.add('selected');
      selectedSize = {key: s.key, price: s.price};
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
  addToCart(pendingItem.id, pendingItem.name, selectedSize.price, pendingItem.img, selectedSize.key);
  closeSizeModal();
}

function addToCart(id, name, price, img, size) {
  const key = id + '_' + size;
  const e = cart.find(i => i.key === key);
  if (e) e.qty++;
  else cart.push({key, id, name, price: parseFloat(price), img, size, qty: 1});
  saveCart(); renderCart(); showToast('☕ ' + name + ' added!');
}
function removeFromCart(key){cart=cart.filter(i=>i.key!==key);saveCart();renderCart();}
function changeQty(key,d){const i=cart.find(x=>x.key===key);if(i){i.qty+=d;if(i.qty<=0)cart=cart.filter(x=>x.key!==key);}saveCart();renderCart();}
function saveCart(){localStorage.setItem('brewCart',JSON.stringify(cart));}
function renderCart(){
  const c=document.getElementById('cartItems'),b=document.getElementById('cartBadge'),total=cart.reduce((s,i)=>s+i.price*i.qty,0);
  b.textContent=cart.reduce((s,i)=>s+i.qty,0);
  document.getElementById('cartTotal').textContent='₱'+total.toFixed(2);
  if(!cart.length){c.innerHTML='<div class="cart-empty"><span style="font-size:3rem;display:block;margin-bottom:1rem">☕</span><p>Cart is empty</p></div>';return;}
  c.innerHTML=cart.map(i=>`<div class="cart-item"><img src="${i.img}" class="cart-item-img"><div class="cart-item-info"><div class="cart-item-name">${i.name}${i.size!=='regular'?' <span style="font-size:.7rem;color:var(--muted)">('+i.size.toUpperCase()+')</span>':''}</div><div class="cart-item-price">₱${i.price.toFixed(2)}</div><div class="cart-item-qty"><button class="qty-btn" onclick="changeQty('${i.key}',-1)">−</button><span class="qty-num">${i.qty}</span><button class="qty-btn" onclick="changeQty('${i.key}',1)">+</button></div></div><button class="remove-btn" onclick="removeFromCart('${i.key}')">🗑</button></div>`).join('');
}
function toggleCart(){document.getElementById('cartDrawer').classList.toggle('open');document.getElementById('overlay').classList.toggle('open');}
function showToast(msg){const t=document.getElementById('toast');document.getElementById('toastMsg').textContent=msg;t.classList.add('show');setTimeout(()=>t.classList.remove('show'),3000);}
renderCart();
</script>
</body>
</html>
