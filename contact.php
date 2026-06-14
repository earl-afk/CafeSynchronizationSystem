<?php
require_once 'config.php';
$success = false;
$error = '';

if($_SERVER['REQUEST_METHOD']==='POST'){
    $db = getDB();
    $name    = $db->real_escape_string(trim($_POST['name']??''));
    $email   = $db->real_escape_string(trim($_POST['email']??''));
    $subject = $db->real_escape_string(trim($_POST['subject']??''));
    $message = $db->real_escape_string(trim($_POST['message']??''));
    if(empty($name)||empty($email)||empty($message)) { $error='Please fill all required fields.'; }
    elseif(!filter_var(trim($_POST['email']),FILTER_VALIDATE_EMAIL)) { $error='Please enter a valid email address.'; }
    else {
        $db->query("INSERT INTO contact_messages (name,email,subject,message) VALUES ('$name','$email','$subject','$message')");
        $success = true;
    }
    $db->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Contact — Cafe & Sync</title>
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
  :root { --espresso:#1a0a00; --roast:#2d1200; --brown:#6b3a2a; --caramel:#c47d3e; --cream:#f5efe6; --foam:#fdf8f2; --gold:#d4a956; --text:#2d1a0e; --muted:#8b6a5a; --white:#fff; --shadow:0 8px 40px rgba(26,10,0,.12); --radius:16px; }
  * { margin:0; padding:0; box-sizing:border-box; }
  body { font-family:'Jost',sans-serif; background:var(--foam); color:var(--text); }
  nav { position:sticky; top:0; z-index:999; display:flex; align-items:center; justify-content:space-between; padding:0 5%; height:72px; background:rgba(26,10,0,.96); backdrop-filter:blur(12px); border-bottom:1px solid rgba(212,169,86,.2); }
  .nav-logo { font-family:'Playfair Display',serif; font-size:1.7rem; color:var(--gold); text-decoration:none; }
  .nav-logo span { font-style:italic; color:var(--caramel); }
  .nav-links { display:flex; gap:2rem; list-style:none; }
  .nav-links a { color:var(--cream); text-decoration:none; font-size:.9rem; font-weight:500; letter-spacing:.5px; text-transform:uppercase; transition:color .3s; }
  .nav-links a:hover, .nav-links a.active { color:var(--gold); }
  .page-hero { background:linear-gradient(135deg,var(--roast),#5c2a10); padding:5rem 5% 3rem; text-align:center; color:var(--cream); position:relative; overflow:hidden; }
  .page-hero::before { content:''; position:absolute; inset:0; background:url('https://images.unsplash.com/photo-1447933601403-0c6688de566e?w=1200') center/cover; opacity:.12; }
  .page-hero > * { position:relative; }
  .page-hero h1 { font-family:'Playfair Display',serif; font-size:clamp(2rem,5vw,3rem); color:var(--gold); }
  .page-hero p { color:rgba(245,239,230,.7); margin-top:.8rem; }

  .contact-layout { display:grid; grid-template-columns:1fr 1.3fr; gap:3rem; padding:4rem 5%; max-width:1100px; margin:0 auto; }
  @media(max-width:800px) { .contact-layout { grid-template-columns:1fr; } }

  .contact-info h2 { font-family:'Playfair Display',serif; font-size:2rem; color:var(--espresso); margin-bottom:1rem; }
  .contact-info h2 em { color:var(--caramel); font-style:italic; }
  .contact-info p { color:var(--muted); line-height:1.7; margin-bottom:2rem; }
  .info-card { background:var(--white); border-radius:12px; padding:1.2rem 1.5rem; margin-bottom:1rem; box-shadow:0 2px 15px rgba(0,0,0,.06); display:flex; gap:1rem; align-items:flex-start; border-left:3px solid var(--gold); }
  .info-card .icon { font-size:1.5rem; flex-shrink:0; }
  .info-card h4 { font-size:.75rem; letter-spacing:2px; text-transform:uppercase; color:var(--caramel); font-weight:600; margin-bottom:.2rem; }
  .info-card p { color:var(--muted); font-size:.9rem; margin-bottom:0; }

  .form-card { background:var(--white); border-radius:var(--radius); padding:2.5rem; box-shadow:var(--shadow); }
  .form-title { font-family:'Playfair Display',serif; font-size:1.5rem; color:var(--espresso); margin-bottom:1.5rem; }
  .form-group { margin-bottom:1.2rem; }
  .form-group label { display:block; font-size:.78rem; font-weight:600; color:var(--brown); text-transform:uppercase; letter-spacing:1px; margin-bottom:.4rem; }
  .form-group input, .form-group select, .form-group textarea { width:100%; padding:.85rem 1.2rem; border:2px solid rgba(107,58,42,.15); border-radius:10px; font-family:'Jost',sans-serif; font-size:.9rem; color:var(--text); background:var(--foam); outline:none; transition:border .3s; resize:vertical; }
  .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color:var(--caramel); }
  .form-row { display:grid; grid-template-columns:1fr 1fr; gap:1rem; }
  .error-msg { background:#fff0f0; border:1px solid #f5c6c6; color:#c0392b; padding:.8rem 1rem; border-radius:8px; font-size:.85rem; margin-bottom:1rem; }
  .success-msg { background:#f0fff4; border:1px solid #a3e4b5; color:#27ae60; padding:1.5rem; border-radius:12px; text-align:center; }
  .submit-btn { width:100%; padding:1.1rem; background:var(--espresso); color:var(--gold); border:none; border-radius:50px; font-family:'Jost',sans-serif; font-weight:700; font-size:1rem; letter-spacing:1px; text-transform:uppercase; cursor:pointer; transition:all .3s; margin-top:.5rem; }
  .submit-btn:hover { background:var(--brown); }

  footer { background:var(--espresso); color:var(--cream); text-align:center; padding:2rem; font-size:.85rem; margin-top:2rem; }
  footer a { color:var(--gold); text-decoration:none; }
</style>
</head>
<body>
<nav>
  <a href="index.php" class="nav-logo">Cafe <span>&</span> Sync</a>
  <ul class="nav-links">
    <li><a href="index.php">Home</a></li>
    <li><a href="menu.php">Menu</a></li>
    <li><a href="order.php">Order</a></li>
    <li><a href="reservation.php">Reserve</a></li>
    <li><a href="contact.php" class="active">Contact</a></li>
  </ul>
</nav>

<div class="page-hero">
  <p style="font-size:.75rem;letter-spacing:4px;text-transform:uppercase;color:var(--gold);margin-bottom:.8rem">We'd Love to Hear From You</p>
  <h1>Get in <em>Touch</em></h1>
  <p>Questions, feedback, or just want to say hi?</p>
</div>

<div class="contact-layout">
  <div class="contact-info">
    <h2>Let's <em>Connect</em></h2>
    <p>Whether you have a question about our menu, want to book an event, or simply want to share your experience — we're here for you.</p>
    <div class="info-card"><span class="icon">📍</span><div><h4>Location</h4><p>6 Boles Fairmont Subdivision,<br> Quezon City, Philippines, 1127</p></div></div>
    <div class="info-card"><span class="icon">📞</span><div><h4>Phone</h4><p>+63 9579595651</p></div></div>
    <div class="info-card"><span class="icon">✉️</span><div><h4>Email</h4><p>WeLove@CafeSync.ph</p></div></div>
    <div class="info-card"><span class="icon">🕐</span><div><h4>Hours</h4><p>Monday–Friday: 7:00 AM – 9:00 PM<br>Saturday–Sunday: 8:00 AM – 10:00 PM</p></div></div>
  </div>

  <div class="form-card">
    <h3 class="form-title">✉️ Send a Message</h3>
    <?php if($success): ?>
    <div class="success-msg">
      <div style="font-size:3rem;margin-bottom:.5rem">💌</div>
      <h3 style="font-family:'Playfair Display',serif;margin-bottom:.5rem">Message Sent!</h3>
      <p>Thank you for reaching out. We'll get back to you within 24 hours.</p>
      <a href="contact.php" style="display:inline-block;margin-top:1rem;padding:.7rem 1.5rem;background:var(--espresso);color:var(--gold);text-decoration:none;border-radius:50px;font-weight:700;font-size:.85rem">Send Another →</a>
    </div>
    <?php else: ?>
    <?php if($error): ?><div class="error-msg">⚠️ <?= $error ?></div><?php endif; ?>
    <form method="POST">
      <div class="form-row">
        <div class="form-group">
          <label>Your Name *</label>
          <input type="text" name="name" placeholder="Juan dela Cruz" required value="<?= htmlspecialchars($_POST['name']??'') ?>">
        </div>
        <div class="form-group">
          <label>Email Address *</label>
          <input type="email" name="email" placeholder="juan@email.com" required value="<?= htmlspecialchars($_POST['email']??'') ?>">
        </div>
      </div>
      <div class="form-group">
        <label>Subject</label>
        <select name="subject">
          <option value="">— Select a topic —</option>
          <option value="General Inquiry" <?= ($_POST['subject']??'')==='General Inquiry'?'selected':'' ?>>General Inquiry</option>
          <option value="Menu & Products" <?= ($_POST['subject']??'')==='Menu & Products'?'selected':'' ?>>Menu & Products</option>
          <option value="Events & Private Bookings" <?= ($_POST['subject']??'')==='Events & Private Bookings'?'selected':'' ?>>Events & Private Bookings</option>
          <option value="Feedback" <?= ($_POST['subject']??'')==='Feedback'?'selected':'' ?>>Feedback</option>
          <option value="Careers" <?= ($_POST['subject']??'')==='Careers'?'selected':'' ?>>Careers</option>
          <option value="Other" <?= ($_POST['subject']??'')==='Other'?'selected':'' ?>>Other</option>
        </select>
      </div>
      <div class="form-group">
        <label>Message *</label>
        <textarea name="message" rows="6" placeholder="Write your message here..." required><?= htmlspecialchars($_POST['message']??'') ?></textarea>
      </div>
      <button type="submit" class="submit-btn">Send Message →</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<footer>
  <p>© 2025 Cafe & Sync · <a href="index.php">Home</a> · <a href="menu.php">Menu</a> · Made with ☕ in Fairview</p>
</footer>
</body>
</html>
