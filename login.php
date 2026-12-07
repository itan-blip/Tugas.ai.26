<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

if (isLoggedIn()) {
    redirect('index.php');
}

$error = '';
$pdo = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['demo_login'])) {
        $stmt = $pdo->prepare("SELECT id, nama, email, role FROM users WHERE email = 'admin@workshop.id' LIMIT 1");
        $stmt->execute();
        $user = $stmt->fetch();
        if ($user) {
            $_SESSION['user'] = $user;
            setFlash('success', 'Selamat datang di WorkPlan Pro Workshop, ' . $user['nama'] . '.');
            redirect('index.php');
        }
    }

    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($email === '' || $password === '') {
        $error = 'Email dan kata sandi wajib diisi.';
    } else {
        $stmt = $pdo->prepare("SELECT id, nama, email, password_hash, role FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password_hash'])) {
            unset($user['password_hash']);
            $_SESSION['user'] = $user;
            setFlash('success', 'Login berhasil. Selamat bertugas, ' . $user['nama'] . '.');
            redirect('index.php');
        } else {
            $error = 'Email atau kata sandi tidak sesuai.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Masuk — WorkPlan Pro Workshop</title>
  <link rel="stylesheet" href="assets/css/style.css">
  <style>
    body {
      background: linear-gradient(135deg, #0f172a 0%, #1e293b 55%, #0f172a 100%);
      min-height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 20px;
    }
    .login-card {
      width: 100%;
      max-width: 440px;
      background: #ffffff;
      border-radius: 16px;
      padding: 32px;
      box-shadow: 0 25px 50px rgba(0,0,0,0.35);
    }
    .login-head { text-align: center; margin-bottom: 24px; }
    .login-logo {
      width: 52px; height: 52px; border-radius: 14px; margin: 0 auto 14px;
      background: linear-gradient(135deg, #2563eb, #1d4ed8);
      color: #fff; display: flex; align-items: center; justify-content: center;
    }
    .demo-box {
      margin-top: 18px;
      padding: 14px;
      border-radius: 10px;
      background: #f8fafc;
      border: 1px dashed #cbd5e1;
      font-size: 12.5px;
    }
  </style>
</head>
<body>
  <div class="login-card">
    <div class="login-head">
      <div class="login-logo">
        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
          <path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>
        </svg>
      </div>
      <h1 style="margin:0; font-size:21px;">Sistem Penjadwalan &amp; Workplan</h1>
      <p class="text-muted text-sm mt-1">Sinkronisasi jadwal customer, kapasitas teknisi, bay, dan material workshop</p>
    </div>

    <?php if ($error !== ''): ?>
      <div class="alert alert-danger"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="POST">
      <div class="form-group">
        <label class="form-label">Email</label>
        <input type="email" name="email" class="form-control" value="admin@workshop.id" placeholder="admin@workshop.id" required>
      </div>
      <div class="form-group">
        <label class="form-label">Kata Sandi</label>
        <input type="password" name="password" class="form-control" value="admin123" placeholder="••••••••" required>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%; padding:10px;">Masuk ke Dashboard</button>
    </form>

    <div class="demo-box">
      <div style="font-weight:600; margin-bottom:6px;">Akun Demo Evaluasi:</div>
      <div class="text-muted">Email: <code>admin@workshop.id</code> &bull; Sandi: <code>admin123</code></div>
      <form method="POST" style="margin-top:10px;">
        <button type="submit" name="demo_login" value="1" class="btn btn-outline btn-sm" style="width:100%;">
          Masuk Cepat sebagai Manajer Workshop
        </button>
      </form>
    </div>
  </div>
</body>
</html>
