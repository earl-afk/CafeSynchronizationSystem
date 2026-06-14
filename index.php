<?php
require_once 'config.php';
$loggedInUser = function_exists('currentUser') ? currentUser() : null;
$db = getDB();

// Fetch featured items
$featured = $db->query("SELECT m.*, m.base_price AS price, c.name as category_name FROM menu_items m JOIN categories c ON m.category_id = c.id WHERE m.is_featured = 1 AND m.is_available = 1 LIMIT 6");
$featuredItems = $featured->fetch_all(MYSQLI_ASSOC);

// Fetch categories
$cats = $db->query("SELECT * FROM categories ORDER BY id");
$categories = $cats->fetch_all(MYSQLI_ASSOC);

$db->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Cafe&Sync - Homepage</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
  :root {
    --espresso: #1a0a00;
    --roast: #2d1200;
    --brown: #6b3a2a;
    --caramel: #c47d3e;
    --cream: #f5efe6;
    --foam: #fdf8f2;
    --gold: #d4a956;
    --text: #2d1a0e;
    --muted: #8b6a5a;
    --white: #fff;
    --shadow: 0 8px 40px rgba(26,10,0,.15);
    --radius: 16px;
  }
  * { margin:0; padding:0; box-sizing:border-box; }
  html { scroll-behavior: smooth; }
  body { font-family:'Jost',sans-serif; background:var(--foam); color:var(--text); overflow-x:hidden; }

  /* ─── NAV ─── */
  nav {
    position:fixed; top:0; left:0; right:0; z-index:999;
    display:flex; align-items:center; justify-content:space-between;
    padding:0 5%; height:72px;
    background:rgba(26,10,0,.92); backdrop-filter:blur(12px);
    border-bottom:1px solid rgba(212,169,86,.2);
    transition:all .3s;
  }
  .nav-logo { 
    font-family:'Playfair Display',serif; font-size:1.7rem; 
    color:var(--gold); letter-spacing:1px; text-decoration:none;
  }
  .nav-logo span { font-style:italic; color:var(--caramel); }
  .nav-links { display:flex; gap:2rem; list-style:none; }
  .nav-links a { 
    color:var(--cream); text-decoration:none; font-size:.9rem; 
    font-weight:500; letter-spacing:.5px; text-transform:uppercase;
    transition:color .3s; position:relative; padding-bottom:4px;
  }
  .nav-links a::after {
    content:''; position:absolute; bottom:0; left:0; right:0; height:1px;
    background:var(--gold); transform:scaleX(0); transition:transform .3s;
  }
  .nav-links a:hover { color:var(--gold); }
  .nav-links a:hover::after { transform:scaleX(1); }
  .nav-cta {
    background:var(--gold); color:var(--espresso); border:none;
    padding:.6rem 1.5rem; border-radius:50px; font-family:'Jost',sans-serif;
    font-weight:600; font-size:.85rem; cursor:pointer; letter-spacing:.5px;
    text-transform:uppercase; transition:all .3s; text-decoration:none;
  }
  .nav-cta:hover { background:var(--caramel); transform:translateY(-1px); }
  /* ─── PROFILE DROPDOWN ─── */
  .nav-profile-wrap { position:relative; }
  .nav-profile {
    width:36px; height:36px; border-radius:50%;
    border:1.5px solid rgba(212,169,86,.4);
    display:flex; align-items:center; justify-content:center;
    color:var(--cream); text-decoration:none; transition:all .3s;
    background:rgba(255,255,255,.07); flex-shrink:0; cursor:pointer;
  }
  .nav-profile:hover, .nav-profile.open { border-color:var(--gold); background:rgba(212,169,86,.18); color:var(--gold); }
  .nav-profile svg { width:18px; height:18px; fill:none; stroke:currentColor; stroke-width:1.8; stroke-linecap:round; stroke-linejoin:round; }
  .profile-dropdown {
    position:absolute; top:calc(100% + 10px); right:0;
    background:var(--espresso); border:1px solid rgba(212,169,86,.2);
    border-radius:12px; min-width:190px; box-shadow:0 12px 40px rgba(0,0,0,.4);
    overflow:hidden; opacity:0; visibility:hidden;
    transform:translateY(-6px); transition:all .22s cubic-bezier(.4,0,.2,1);
    z-index:1100;
  }
  .profile-dropdown.open { opacity:1; visibility:visible; transform:translateY(0); }
  .pd-header {
    padding:.9rem 1.1rem .7rem; border-bottom:1px solid rgba(212,169,86,.12);
  }
  .pd-name { font-weight:600; font-size:.88rem; color:var(--gold); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .pd-label { font-size:.72rem; color:var(--muted); margin-top:.1rem; }
  .pd-item {
    display:flex; align-items:center; gap:.7rem;
    padding:.7rem 1.1rem; color:var(--cream); text-decoration:none;
    font-size:.84rem; font-weight:500; transition:background .18s;
  }
  .pd-item:hover { background:rgba(212,169,86,.1); color:var(--gold); }
  .pd-item.danger { color:rgba(248,113,113,.8); }
  .pd-item.danger:hover { background:rgba(248,113,113,.08); color:#f87171; }
  .pd-divider { height:1px; background:rgba(212,169,86,.1); margin:0; }

  .hamburger { display:none; flex-direction:column; gap:5px; cursor:pointer; }
  .hamburger span { width:24px; height:2px; background:var(--cream); border-radius:2px; transition:all .3s; }

  /* ─── HERO SLIDER ─── */
  .hero {
    height:100vh; position:relative; overflow:hidden;
    display:flex; align-items:center;
  }
  .slide {
    position:absolute; inset:0; opacity:0; transition:opacity 1s ease;
    background-size:cover; background-position:center;
    display:flex; align-items:center; justify-content:center;
  }
  .slide.active { opacity:1; }
  .slide::before {
    content:''; position:absolute; inset:0;
    background:linear-gradient(135deg, rgba(26,10,0,.8) 0%, rgba(26,10,0,.3) 100%);
  }
  .slide-content {
    position:relative; z-index:2; text-align:center; color:var(--white);
    max-width:700px; padding:0 2rem; animation:slideUp .8s ease both;
  }
  .slide.active .slide-content { animation:slideUp .8s ease both; }
  @keyframes slideUp {
    from { opacity:0; transform:translateY(30px); }
    to { opacity:1; transform:translateY(0); }
  }
  .slide-eyebrow {
    font-size:.8rem; letter-spacing:4px; text-transform:uppercase;
    color:var(--gold); margin-bottom:1rem; font-weight:500;
  }
  .slide-title {
    font-family:'Playfair Display',serif; font-size:clamp(2.5rem,6vw,4.5rem);
    line-height:1.1; margin-bottom:1.2rem; font-weight:700;
  }
  .slide-title em { color:var(--gold); font-style:italic; }
  .slide-subtitle { font-size:1.1rem; opacity:.85; margin-bottom:2rem; font-weight:300; line-height:1.6; }
  .slide-btns { display:flex; gap:1rem; justify-content:center; flex-wrap:wrap; }
  .btn-primary {
    background:var(--gold); color:var(--espresso);
    padding:.9rem 2.2rem; border-radius:50px; text-decoration:none;
    font-weight:700; font-size:.9rem; letter-spacing:.5px; text-transform:uppercase;
    transition:all .3s; border:2px solid var(--gold);
  }
  .btn-primary:hover { background:transparent; color:var(--gold); transform:translateY(-2px); }
  .btn-outline {
    background:transparent; color:var(--white);
    padding:.9rem 2.2rem; border-radius:50px; text-decoration:none;
    font-weight:600; font-size:.9rem; letter-spacing:.5px; text-transform:uppercase;
    border:2px solid rgba(255,255,255,.5); transition:all .3s;
  }
  .btn-outline:hover { border-color:var(--white); background:rgba(255,255,255,.1); }
  
  /* Slider controls */
  .slider-controls {
    position:absolute; bottom:2.5rem; left:50%; transform:translateX(-50%);
    display:flex; gap:.3  rem; z-index:10;
  }
  .dot {
    width:8px; height:8px; border-radius:50%; background:rgba(255,255,255,.4);
    cursor:pointer; transition:all .3s; border:none; 
  }
  .dot.active { background:var(--gold); width:28px; border-radius:4px; }
  .slider-arrows {
    position:absolute; top:50%; right:0%; transform:translateY(-50%);
    width:100%; display:flex; justify-content:space-between;
    padding:0 5rem; z-index:10; pointer-events:none; 
  }
  .arrow {
    pointer-events:all; width:48px; height:48px; border-radius:50%;
    background:rgba(255,255,255,.15); backdrop-filter:blur(8px);
    border:1px solid rgba(255,255,255,.3); color:var(--white);
    font-size:1.2rem; cursor:pointer; display:flex; align-items:center;
    justify-content:center; transition:all .3s; 
  }
  .arrow:hover { background:var(--gold); color:var(--espresso); border-color:var(--gold); }

  /* ─── SECTIONS ─── */
  section { padding:6rem 5%; }
  .section-header { text-align:center; margin-bottom:3.5rem; }
  .eyebrow {
    font-size:.75rem; letter-spacing:4px; text-transform:uppercase;
    color:var(--caramel); font-weight:600; margin-bottom:.8rem; display:block;
  }
  .section-title {
    font-family:'Playfair Display',serif; font-size:clamp(2rem,4vw,3rem);
    color:var(--espresso); line-height:1.2;
  }
  .section-title em { color:var(--caramel); font-style:italic; }
  .section-sub { color:var(--muted); margin-top:.8rem; font-size:1rem; font-weight:300; }
  .divider {
    width:60px; height:2px; background:var(--gold);
    margin:1.2rem auto 0; border-radius:2px;
  }

  /* ─── MARQUEE STRIP ─── */
  .marquee-strip {
    background:var(--espresso); overflow:hidden; padding:1rem 0;
    border-top:1px solid rgba(212,169,86,.2); border-bottom:1px solid rgba(212,169,86,.2);
  }
  .marquee-track {
    display:flex; gap:3rem; animation:marquee 25s linear infinite;
    white-space:nowrap;
  }
  .marquee-item {
    color:var(--gold); font-size:.8rem; letter-spacing:3px;
    text-transform:uppercase; font-weight:500; flex-shrink:0;
    display:flex; align-items:center; gap:1rem;
  }
  .marquee-item::before { content:'✦'; opacity:.6; }
  @keyframes marquee { from{transform:translateX(0)} to{transform:translateX(-50%)} }

  /* ─── FEATURED CARDS ─── */
  .featured-grid {
    display:grid; grid-template-columns:repeat(auto-fill,minmax(280px,1fr)); gap:1.8rem;
  }
  .menu-card {
    background:var(--white); border-radius:var(--radius); overflow:hidden;
    box-shadow:var(--shadow); transition:all .4s; cursor:pointer;
    border:1px solid rgba(107,58,42,.08);
  }
  .menu-card:hover { transform:translateY(-6px); box-shadow:0 20px 60px rgba(26,10,0,.2); }
  .card-img {
    width:100%; height:200px; object-fit:cover;
    transition:transform .5s; display:block;
  }
  .menu-card:hover .card-img { transform:scale(1.05); }
  .card-img-wrap { overflow:hidden; position:relative; }
  .card-badge {
    position:absolute; top:12px; right:12px;
    background:var(--gold); color:var(--espresso);
    font-size:.65rem; letter-spacing:1px; text-transform:uppercase;
    padding:.3rem .7rem; border-radius:50px; font-weight:700;
  }
  .card-body { padding:1.4rem; }
  .card-category { 
    font-size:.7rem; letter-spacing:2px; text-transform:uppercase;
    color:var(--caramel); font-weight:600; margin-bottom:.4rem;
  }
  .card-name {
    font-family:'Playfair Display',serif; font-size:1.2rem;
    color:var(--espresso); margin-bottom:.5rem; font-weight:700;
  }
  .card-desc { font-size:.85rem; color:var(--muted); line-height:1.5; margin-bottom:1rem; }
  .card-footer { display:flex; align-items:center; justify-content:space-between; }
  .card-price {
    font-family:'Playfair Display',serif; font-size:1.4rem;
    color:var(--brown); font-weight:700;
  }
  .add-btn {
    background:var(--espresso); color:var(--gold);
    border:none; width:38px; height:38px; border-radius:50%;
    font-size:1.3rem; cursor:pointer; display:flex; align-items:center;
    justify-content:center; transition:all .3s;
  }
  .add-btn:hover { background:var(--gold); color:var(--espresso); transform:rotate(90deg); }

  /* ─── ABOUT STRIP ─── */
  .about-strip {
    background:var(--espresso); color:var(--cream);
    display:grid; grid-template-columns:1fr 1fr; gap:0;
    min-height:500px; overflow:hidden;
  }
  .about-img {
    background:url('https://images.unsplash.com/photo-1501339847302-ac426a4a7cbb?w=800') center/cover;
    min-height:400px;
  }
  .about-content {
    padding:5rem; display:flex; flex-direction:column; justify-content:center;
  }
  .about-content .eyebrow { color:var(--gold); }
  .about-title {
    font-family:'Playfair Display',serif; font-size:2.5rem;
    line-height:1.2; margin:1rem 0; color:var(--cream);
  }
  .about-title em { color:var(--gold); font-style:italic; }
  .about-text { color:rgba(245,239,230,.7); font-weight:300; line-height:1.8; margin-bottom:2rem; }
  .stats { display:flex; gap:2.5rem; margin-top:1rem; }
  .stat-num {
    font-family:'Playfair Display',serif; font-size:2.5rem;
    color:var(--gold); font-weight:700; display:block;
  }
  .stat-label { font-size:.75rem; letter-spacing:2px; text-transform:uppercase; color:var(--muted); }

  /* ─── TESTIMONIALS ─── */
  .testimonials { background:var(--cream); }
  .testimonial-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(280px,1fr)); gap:1.5rem; }
  .testimonial-card {
    background:var(--white); padding:2rem; border-radius:var(--radius);
    border-left:3px solid var(--gold); box-shadow:var(--shadow);
    transition:transform .3s;
  }
  .testimonial-card:hover { transform:translateY(-4px); }
  .stars { color:var(--gold); font-size:1rem; margin-bottom:1rem; }
  .testimonial-text { font-size:.95rem; color:var(--muted); line-height:1.7; font-style:italic; margin-bottom:1.2rem; }
  .testimonial-author { display:flex; align-items:center; gap:.8rem; }
  .author-avatar {
    width:100px; height:100px; border-radius:50%; background:var(--caramel);
    display:flex; align-items:center; justify-content:center;
    font-family:'Playfair Display',serif; color:var(--white); font-size:1rem;
    overflow:hidden; flex-shrink:0;
  }
  .author-avatar img {
    width:100%; height:100%; object-fit:cover; border-radius:50%;
    display:block;
  }
  .author-name { font-weight:600; font-size:.9rem; color:var(--espresso); }
  .author-tag { font-size:.75rem; color:var(--muted); }

  /* ─── NEWSLETTER ─── */
  .newsletter {
    background:linear-gradient(135deg, var(--roast) 0%, #4a1e0a 100%);
    text-align:center; color:var(--cream); position:relative; overflow:hidden;
  }
  .newsletter::before {
    content:''; position:absolute; inset:0;
    background:url('https://images.unsplash.com/photo-1447933601403-0c6688de566e?w=1200') center/cover;
    opacity:.1;
  }
  .newsletter > * { position:relative; z-index:1; }
  .newsletter .section-title { color:var(--cream); }
  .newsletter p { color:rgba(245,239,230,.7); max-width:500px; margin:0 auto 2rem; }
  .newsletter-form { display:flex; gap:1rem; max-width:460px; margin:0 auto; }
  .newsletter-form input {
    flex:1; padding:.9rem 1.4rem; border-radius:50px;
    border:1px solid rgba(212,169,86,.4); background:rgba(255,255,255,.08);
    color:var(--cream); font-family:'Jost',sans-serif; font-size:.9rem; outline:none;
  }
  .newsletter-form input::placeholder { color:rgba(245,239,230,.4); }
  .newsletter-form input:focus { border-color:var(--gold); }
  .newsletter-form button {
    background:var(--gold); color:var(--espresso); border:none;
    padding:.9rem 1.8rem; border-radius:50px; cursor:pointer;
    font-weight:700; font-family:'Jost',sans-serif; font-size:.85rem;
    letter-spacing:.5px; text-transform:uppercase; transition:all .3s; white-space:nowrap;
  }
  .newsletter-form button:hover { background:var(--caramel); }

  /* ─── FOOTER ─── */
  footer {
    background:var(--espresso); color:var(--cream); padding:4rem 5% 2rem;
  }
  .footer-grid {
    display:grid; grid-template-columns:2fr 1fr 1fr 1.5fr; gap:3rem;
    margin-bottom:3rem; padding-bottom:3rem;
    border-bottom:1px solid rgba(212,169,86,.15);
  }
  .footer-brand { }
  .footer-logo {
    font-family:'Playfair Display',serif; font-size:1.8rem;
    color:var(--gold); margin-bottom:1rem; display:block;
  }
  .footer-desc { color:rgba(245,239,230,.6); font-size:.85rem; line-height:1.7; margin-bottom:1.5rem; }
  .socials { display:flex; gap:.8rem; }
  .social-btn {
    width:36px; height:36px; border-radius:50%;
    border:1px solid rgba(212,169,86,.3); display:flex; align-items:center;
    justify-content:center; color:var(--gold); text-decoration:none;
    font-size:.85rem; transition:all .3s;
  }
  .social-btn:hover { background:var(--gold); color:var(--espresso); }
  .footer-heading { 
    font-size:.75rem; letter-spacing:3px; text-transform:uppercase;
    color:var(--gold); margin-bottom:1.2rem; font-weight:600;
  }
  .footer-links { list-style:none; }
  .footer-links li { margin-bottom:.7rem; }
  .footer-links a {
    color:rgba(245,239,230,.6); text-decoration:none; font-size:.85rem;
    transition:color .3s; display:flex; align-items:center; gap:.5rem;
  }
  .footer-links a:hover { color:var(--gold); }
  .footer-contact li {
    display:flex; gap:.8rem; align-items:flex-start;
    margin-bottom:.8rem; font-size:.85rem; color:rgba(245,239,230,.6);
  }
  .footer-contact .icon { color:var(--gold); flex-shrink:0; margin-top:1px; }
  .footer-bottom {
    display:flex; justify-content:space-between; align-items:center;
    font-size:.75rem; color:rgba(245,239,230,.4);
  }



  /* ─── RESPONSIVE ─── */
  @media(max-width:900px) {
    .about-strip { grid-template-columns:1fr; }
    .about-img { min-height:300px; }
    .about-content { padding:3rem 5%; }
    .footer-grid { grid-template-columns:1fr 1fr; }
  }
  @media(max-width:600px) {
    .nav-links { display:none; }
    .hamburger { display:flex; }
    .newsletter-form { flex-direction:column; }
    .footer-grid { grid-template-columns:1fr; }
    .footer-bottom { flex-direction:column; gap:1rem; text-align:center; }
    .stats { gap:1.5rem; }
  }
</style>
</head>
<body>

<!-- NAV -->
<nav id="mainNav">
  <a href="index.php" class="nav-logo">Cafe <span>&</span> Sync</a>
  <ul class="nav-links">
    <li><a href="index.php">Home</a></li>
    <li><a href="menu.php">Menu</a></li>
    <li><a href="reservation.php">Reserve</a></li>
    <li><a href="contact.php">Contact</a></li>
  </ul>
  <div style="display:flex;
        align-items: center;gap:1rem">
    <div class="hamburger" onclick="toggleMobile()"></div>
       <div class="nav-profile-wrap">
      <button class="nav-profile" id="profileBtn" onclick="toggleProfileDropdown()" title="My Account" aria-expanded="false"
              style="font-size:1.4rem;font-weight:300;line-height:1;">
        +
      </button>
      <div class="profile-dropdown" id="profileDropdown">
        <?php if($loggedInUser): ?>
        <div class="pd-header">
          <div class="pd-name"><?= htmlspecialchars($loggedInUser['name']) ?></div>
          <div class="pd-label">Signed in</div>
        </div>
        <a href="reservation.php" class="pd-item">📅 My Reservations</a>
        <div class="pd-divider"></div>
        <a href="logout.php" class="pd-item danger">⬡ Sign Out</a>
        <?php else: ?>
        <div class="pd-header">
          <div class="pd-name">Welcome!</div>
          <div class="pd-label">Sign in to your account</div>
        </div>
        <a href="login.php" class="pd-item">🔑 Sign In</a>
        <?php endif; ?>
      </div>
    </div>
      <span></span><span></span><span></span>
    </div>
  </div>
</nav>

<!-- HERO SLIDER -->
<section class="hero" id="home">
  <?php
  $slides = [
    ['img'=>'https://images.unsplash.com/photo-1442512595331-e89e73853f31?w=1600','tag'=>'Est. 2026 · Fairview','title'=>'Where coffee <em> meets </em>seamless technology','sub'=>'Handcrafted coffee made from ethically sourced beans, brewed to perfection by our passionate baristas.','btn1'=>'Explore Menu','btn2'=>'Reserve a Table','link1'=>'menu.php','link2'=>'reservation.php'],
    ['img'=>'https://images.unsplash.com/photo-1509042239860-f550ce710b93?w=1600','tag'=>'Morning Ritual','title'=>'Start Your Day <em>Right</em>','sub'=>'Our signature breakfast menu pairs perfectly with your morning coffee. Fresh pastries and hearty sandwiches await.','btn1'=>'See Our Menu','btn2'=>'Get in Touch','link1'=>'menu.php','link2'=>'contact.php'],
  ];
  foreach($slides as $i => $s): ?>
    <div class="slide <?= $i===0?'active':'' ?>" style="background-image:url('<?= $s['img'] ?>')">
      <div class="slide-content">
        <p class="slide-eyebrow"><?= $s['tag'] ?></p>
        <h1 class="slide-title"><?= $s['title'] ?></h1>
        <p class="slide-subtitle"><?= $s['sub'] ?></p>
        <div class="slide-btns">
          <a href="<?= $s['link1'] ?>" class="btn-primary"><?= $s['btn1'] ?></a>
          <a href="<?= $s['link2'] ?>" class="btn-outline"><?= $s['btn2'] ?></a>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
  
  <div class="slider-arrows">
    <button class="arrow" onclick="changeSlide(-1)">&#8592;</button>
    <button class="arrow" onclick="changeSlide(1)">&#8594;</button>
  </div>
  <div class="slider-controls">
    <?php for($i=0;$i<count($slides);$i++): ?>
      <button class="dot <?= $i===0?'active':'' ?>" onclick="goToSlide(<?=$i?>)"></button>
    <?php endfor; ?>
  </div>
</section>

<!-- MARQUEE -->
<div class="marquee-strip">
  <div class="marquee-track">
    <?php for($i=0;$i<3;$i++): ?>
      <span class="marquee-item">Fresh Roasted Daily</span>
      <span class="marquee-item">Ethically Sourced Beans</span>
      <span class="marquee-item">Free WiFi</span>
      <span class="marquee-item">Vegan Options Available</span>
      <span class="marquee-item">Live Music Fridays</span>
      <span class="marquee-item">Free Cookies every birthdays </span>
      <span class="marquee-item">Open 7 Days a Week</span>
      <span class="marquee-item">Seasonal Specials</span>
    <?php endfor; ?>
  </div>
</div>

<!-- ABOUT STRIP -->
<div class="about-strip">
  <div class="about-img"></div>
  <div class="about-content">
    <span class="eyebrow">Our Story</span>
    <h2 class="about-title">More Than Just <em>Coffee</em></h2>
    <p class="about-text">Born in the heart of Fairview, Cafe & Sync. started as a dream shared over a late-night espresso. Today, we serve hundreds of coffee lovers daily, staying true to our promise: exceptional coffee, warm hospitality, and a space where everyone belongs.</p>
    <p class="about-text">Every bean is carefully selected from small farms across the Philippines, Ethiopia, and Colombia — roasted in-house to bring out the most complex, delicious flavors.</p>
    <div class="stats">
      <div><span class="stat-num">1+</span><span class="stat-label">Years Brewing</span></div>
      <div><span class="stat-num">50+</span><span class="stat-label">Daily Guests</span></div>
      <div><span class="stat-num">18</span><span class="stat-label">Signature Drinks</span></div>
    </div>
  </div>
</div>

<!-- TESTIMONIALS -->
<section class="testimonials">
  <div class="section-header">
    <span class="eyebrow">Guest Stories</span>
    <h2 class="section-title">What Our <em>Community</em> Says</h2>
    <div class="divider"></div>
  </div>
  <div class="testimonial-grid">
    <?php
    $testimonials = [
      ['name'=>'Steven Dela Cruz','tag'=>'Coffee lover since 2019','text'=>'Cafe & Sync. is my second home. The Spanish Latte here is absolutely unmatched. The baristas remember my name and order — that\'s what makes it special.','stars'=>5,'initial'=>'S','photo'=>''],
      ['name'=>'Earl Capacia ','tag'=>'Coffee Enthusiast','text'=>'I\'ve tried cafes all over Fairview, and nothing comes close to the Cold Brew here. It\'s smooth, bold, and never bitter. Plus the ambiance is perfect for working remotely.','stars'=>5,'initial'=>'E','photo'=>''],
      ];
    foreach($testimonials as $t): ?>
    <div class="testimonial-card">
      <div class="stars"><?= str_repeat('★',$t['stars']) ?></div>
      <p class="testimonial-text">"<?= $t['text'] ?>"</p>
      <div class="testimonial-author">
        <div class="author-avatar">
          <?php if(!empty($t['photo'])): ?>
            <img src="<?= htmlspecialchars($t['photo']) ?>" alt="<?= htmlspecialchars($t['name']) ?>">
          <?php else: ?>
            <?= htmlspecialchars($t['initial']) ?>
          <?php endif; ?>
        </div>
        <div>
          <div class="author-name"><?= $t['name'] ?></div>
          <div class="author-tag"><?= $t['tag'] ?></div>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</section>


<!-- FOOTER -->
<footer>
  <div class="footer-grid">
    <div class="footer-brand">
      <span class="footer-logo">☕ Cafe Sync</span>  
      <p class="footer-desc">Crafting exceptional coffee experiences since 2025. Where every cup is a story, and every guest is family.</p>
      <div class="socials">
        <a href="https://www.instagram.com/cafe.sync" class="social-btn">🅾</a>
        <a href="https://www.tiktok.com/@cafesync?_r=1&_t=ZS-96LYANqlu36" class="social-btn">【ꚠ】</a>
      </div>
    </div>
    <div>
      <p class="footer-heading">Categories</p>
      <ul class="footer-links">
        <?php foreach($categories as $c): ?>
        <li><a href="menu.php?cat=<?= $c['id'] ?>"><?= $c['icon'] ?> <?= $c['name'] ?></a></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <div>
      <p class="footer-heading">Visit Us</p>
      <ul class="footer-contact footer-links">
        <li><span class="icon">📍</span> 6 Boles Fairmont Subdivision, Quezon City, Philippines, 1127 </li>
        <li><span class="icon">📞</span> +63 9579595651</li>
        <li><span class="icon">✉️</span> WeLove@CafeSync.ph</li>
        <li><span class="icon">🕐</span> Mon–Fri: 7AM – 9PM</li>
        <li><span class="icon">🕐</span> Sat–Sun: 8AM – 10PM</li>
      </ul>
    </div>
  </div>
  <div class="footer-bottom">
    <span>© 2026 Cafe & Sync. All rights reserved.</span>
    <span>Made with ☕ in Fairview</span>
  </div>
</footer>


<script>
// ─── SLIDER ───
let currentSlide = 0;
const slides = document.querySelectorAll('.slide');
const dots = document.querySelectorAll('.dot');
let autoSlide;

function goToSlide(n) {
  slides[currentSlide].classList.remove('active');
  dots[currentSlide].classList.remove('active');
  currentSlide = (n + slides.length) % slides.length;
  slides[currentSlide].classList.add('active');
  dots[currentSlide].classList.add('active');
}
function changeSlide(dir) { goToSlide(currentSlide + dir); resetAuto(); }
function resetAuto() { clearInterval(autoSlide); autoSlide = setInterval(()=>changeSlide(1), 5000); }
resetAuto();

// ─── MOBILE NAV ───
function toggleMobile() {
  const nav = document.querySelector('.nav-links');
  if(nav.style.display === 'flex') { nav.style.display = ''; }
  else { 
    nav.style.cssText = 'display:flex;flex-direction:column;position:fixed;top:72px;left:0;right:0;background:rgba(26,10,0,.97);padding:2rem 5%;gap:1.5rem;z-index:998;';
  }
}

// ─── SCROLL NAV ───
window.addEventListener('scroll', () => {
  const nav = document.getElementById('mainNav');
  if(window.scrollY > 50) { nav.style.background = 'rgba(26,10,0,.98)'; }
  else { nav.style.background = 'rgba(26,10,0,.92)'; }
});

// ─── PROFILE DROPDOWN ───
function toggleProfileDropdown() {
  const dd = document.getElementById('profileDropdown');
  const btn = document.getElementById('profileBtn');
  const isOpen = dd.classList.toggle('open');
  btn.classList.toggle('open', isOpen);
  btn.setAttribute('aria-expanded', isOpen);
}
document.addEventListener('click', function(e) {
  const wrap = document.querySelector('.nav-profile-wrap');
  if (wrap && !wrap.contains(e.target)) {
    document.getElementById('profileDropdown').classList.remove('open');
    document.getElementById('profileBtn').classList.remove('open');
  }
});

// ─── NEWSLETTER ───
function subscribeNewsletter() {
  const email = document.getElementById('newsletterEmail').value;
  if(!email || !email.includes('@')) { alert('Please enter a valid email!'); return; }
  alert('🎉 Welcome to the Cafe & Sync. family!');
  document.getElementById('newsletterEmail').value = '';
}
</script>
</body>
</html>
