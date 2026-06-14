<?php
require_once 'config.php';
if (session_status() === PHP_SESSION_NONE) session_start();

// Already logged in
if (!empty($_SESSION['user_id'])) { header('Location: order.php'); exit; }

$mode   = $_GET['mode'] ?? 'login';   // login | register
$redirect = $_GET['redirect'] ?? 'order.php';
$error  = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $db = getDB();

    if ($mode === 'register') {
        $name     = trim($_POST['name'] ?? '');
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $phone    = trim($_POST['phone'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm  = $_POST['confirm'] ?? '';
        $address  = trim($_POST['address'] ?? '');

        if (!$name || !$email || !$password)        $error = 'All fields are required.';
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) $error = 'Invalid email address.';
        elseif (strlen($password) < 6)              $error = 'Password must be at least 6 characters.';
        elseif ($password !== $confirm)             $error = 'Passwords do not match.';
        else {
            $check = $db->query("SELECT id FROM users WHERE email='" . $db->real_escape_string($email) . "'");
            if ($check->num_rows) {
                $error = 'An account with that email already exists.';
            } else {
                $hash = password_hash($password, PASSWORD_BCRYPT);
                $n = $db->real_escape_string($name);
                $e = $db->real_escape_string($email);
                $p = $db->real_escape_string($phone);
                $a = $db->real_escape_string($address);
                $db->query("INSERT INTO users (name,email,phone,password) VALUES ('$n','$e','$p','$hash')");
                $uid = $db->insert_id;
                // Save default address to user_addresses if provided
                if ($address) {
                    $db->query("INSERT INTO user_addresses (user_id, label, address, is_default) VALUES ($uid, 'Home', '$a', 1)");
                }
                $_SESSION['user_id']   = $uid;
                $_SESSION['user']      = ['id'=>$uid,'name'=>$name,'email'=>$email,'phone'=>$phone];
                header('Location: ' . $redirect); exit;
            }
        }
    } else {
        // Login
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';
        if (!$email || !$password) {
            $error = 'Please enter your email and password.';
        } else {
            $e   = $db->real_escape_string($email);
            $res = $db->query("SELECT * FROM users WHERE email='$e' LIMIT 1");
            $user = $res->fetch_assoc();
            if ($user && password_verify($password, $user['password'])) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['user']    = ['id'=>$user['id'],'name'=>$user['name'],'email'=>$user['email'],'phone'=>$user['phone']];
                header('Location: ' . $redirect); exit;
            } else {
                $error = 'Incorrect email or password.';
            }
        }
    }
    $db->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $mode === 'register' ? 'Create Account' : 'Sign In' ?> — Cafe & Sync</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,600;1,400&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
:root {
  --bg:#0E0B09; --card:#18140F; --border:rgba(196,149,106,.15);
  --caramel:#C4956A; --gold:#D4A956; --cream:#F5ECD7;
  --text:#D0BFA5; --muted:#7A6A54; --error:#F87171; --ok:#4ADE80;
  --radius:18px;
}
*{margin:0;padding:0;box-sizing:border-box;}
body{font-family:'DM Sans',sans-serif;background:var(--bg);min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem;}
body::before{content:'';position:fixed;inset:0;background:radial-gradient(ellipse 60% 50% at 50% 0%, rgba(196,149,106,.08) 0%, transparent 70%);pointer-events:none;}

.box{background:var(--card);border:1px solid var(--border);border-radius:var(--radius);width:100%;max-width:420px;padding:2.8rem 2.4rem;position:relative;overflow:hidden;}
.box::before{content:'';position:absolute;top:-60px;right:-60px;width:180px;height:180px;background:radial-gradient(circle,rgba(196,149,106,.08),transparent 70%);pointer-events:none;}

.brand{text-align:center;margin-bottom:2rem;}
.brand a{font-family:'Cormorant Garamond',serif;font-size:2rem;color:var(--gold);text-decoration:none;letter-spacing:1px;}
.brand a em{color:var(--caramel);font-style:italic;}
.brand p{font-size:.7rem;letter-spacing:.25em;text-transform:uppercase;color:var(--muted);margin-top:.3rem;}

.tabs{display:flex;background:rgba(255,255,255,.03);border-radius:50px;padding:4px;margin-bottom:2rem;border:1px solid var(--border);}
.tab{flex:1;padding:.6rem;text-align:center;border-radius:50px;font-size:.82rem;font-weight:600;cursor:pointer;transition:all .25s;color:var(--muted);border:none;background:none;font-family:'DM Sans',sans-serif;}
.tab.active{background:var(--caramel);color:#0E0B09;}

.form-group{margin-bottom:1.1rem;}
.form-group label{display:block;font-size:.72rem;font-weight:600;letter-spacing:.12em;text-transform:uppercase;color:var(--muted);margin-bottom:.4rem;}
.form-group input{width:100%;padding:.85rem 1rem;background:rgba(255,255,255,.04);border:1.5px solid var(--border);border-radius:10px;font-family:'DM Sans',sans-serif;font-size:.9rem;color:var(--cream);outline:none;transition:border .25s;}
.form-group input:focus{border-color:var(--caramel);}
.form-group input::placeholder{color:var(--muted);}

.err{background:rgba(248,113,113,.1);border:1px solid rgba(248,113,113,.25);color:var(--error);padding:.75rem 1rem;border-radius:8px;font-size:.82rem;margin-bottom:1rem;}
.submit-btn{width:100%;padding:1rem;background:var(--caramel);color:#0E0B09;border:none;border-radius:50px;font-family:'DM Sans',sans-serif;font-weight:700;font-size:.95rem;letter-spacing:.05em;cursor:pointer;transition:all .25s;margin-top:.3rem;}
.submit-btn:hover{background:var(--gold);transform:translateY(-1px);}

.back{text-align:center;margin-top:1.5rem;font-size:.82rem;color:var(--muted);}
.back a{color:var(--caramel);text-decoration:none;font-weight:600;}
</style>
</head>
<body>
<div class="box">
  <div class="brand">
    <a href="index.php">Cafe <em>&</em> Sync</a>
    <p>Customer Portal</p>
  </div>

  <div class="tabs">
    <button class="tab <?= $mode==='login'?'active':'' ?>"
      onclick="location.href='login.php?mode=login&redirect=<?= urlencode($redirect) ?>'">Sign In</button>
    <button class="tab <?= $mode==='register'?'active':'' ?>"
      onclick="location.href='login.php?mode=register&redirect=<?= urlencode($redirect) ?>'">Create Account</button>
  </div>

  <?php if($error): ?><div class="err">⚠ <?= htmlspecialchars($error) ?></div><?php endif; ?>

  <?php if ($mode === 'login'): ?>
  <form method="POST">
    <div class="form-group">
      <label>Email</label>
      <input type="email" name="email" placeholder="you@email.com" required autofocus value="<?= htmlspecialchars($_POST['email']??'') ?>">
    </div>
    <div class="form-group">
      <label>Password</label>
      <input type="password" name="password" placeholder="••••••••" required>
    </div>
    <button type="submit" class="submit-btn">Sign In →</button>
  </form>

  <?php else: ?>
  <form method="POST">
    <div class="form-group">
      <label>Full Name</label>
      <input type="text" name="name" placeholder="Juan dela Cruz" required value="<?= htmlspecialchars($_POST['name']??'') ?>">
    </div>
    <div class="form-group">
      <label>Email</label>
      <input type="email" name="email" placeholder="you@email.com" required value="<?= htmlspecialchars($_POST['email']??'') ?>">
    </div>
    <div class="form-group">
      <label>Phone (optional)</label>
      <input type="tel" name="phone" placeholder="09xxxxxxxxx" maxlength="11" minlength="11" pattern="[0-9]{11}" title="Phone number must be exactly 11 digits" oninput="this.value=this.value.replace(/\D/g,'').slice(0,11)" value="<?= htmlspecialchars($_POST['phone']??'') ?>">
    </div>
    <div class="form-group">
      <label>Default Delivery Address (optional)</label>
      <input type="text" name="address" placeholder="Street, Barangay, City" value="<?= htmlspecialchars($_POST['address']??'') ?>">
    </div>
    <div class="form-group">
      <label>Password</label>
      <input type="password" name="password" placeholder="At least 6 characters" required>
    </div>
    <div class="form-group">
      <label>Confirm Password</label>
      <input type="password" name="confirm" placeholder="••••••••" required>
    </div>
    <button type="submit" class="submit-btn">Create Account →</button>
  </form>
  <?php endif; ?>

  <p class="back"><a href="index.php">← Back to Home</a></p>
</div>
</body>
</html>
