<?php
/** @var string $error @var string $username */
use function TstLicense\Admin\{e, url, csrf_field, take_flashes};
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Sign in · TST MCP Admin</title>
<link rel="stylesheet" href="assets/admin.css?v=2">
</head>
<body class="auth">
<main class="auth-card">
	<div class="brand brand-lg"><img src="assets/logo.png" alt="TST MCP" style="height:46px;width:auto;display:block"></div>
	<p class="muted">License Admin · MCP by Tricky Soft Tech</p>
	<?php foreach ( take_flashes() as $f ) : ?>
		<div class="alert alert-<?= e( $f['type'] ) ?>"><?= e( $f['message'] ) ?></div>
	<?php endforeach; ?>
	<?php if ( '' !== $error ) : ?>
		<div class="alert alert-error"><?= e( $error ) ?></div>
	<?php endif; ?>
	<form method="post" action="<?= e( url( 'login' ) ) ?>" autocomplete="on">
		<?= csrf_field() ?>
		<label>Username <input type="text" name="username" value="<?= e( $username ) ?>" required maxlength="60" autocomplete="username" autofocus></label>
		<label>Password <input type="password" name="password" required maxlength="200" autocomplete="current-password"></label>
		<button type="submit" class="btn btn-primary btn-block">Sign in</button>
	</form>
</main>
</body>
</html>
