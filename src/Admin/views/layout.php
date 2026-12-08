<?php
/** @var string $content @var array $admin @var string $title @var array $flashes */
use function TstLicense\Admin\{e, url, csrf_field};
$current = is_string( $_GET['p'] ?? null ) ? $_GET['p'] : 'dashboard';
$nav     = array( 'dashboard' => 'Dashboard', 'licenses' => 'Licenses', 'payments' => 'Payments', 'create' => 'New license' );
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e( $title ) ?> · TST MCP Admin</title>
<link rel="stylesheet" href="assets/admin.css?v=2">
<script src="assets/admin.js" defer></script>
</head>
<body>
<header class="topbar">
	<a class="brand" href="<?= e( url( 'dashboard' ) ) ?>"><img src="assets/logo.png" alt="TST MCP" style="height:30px;width:auto;display:block"><span class="brand-sub">License Admin</span></a>
	<nav>
		<?php foreach ( $nav as $page => $label ) : ?>
			<a href="<?= e( url( $page ) ) ?>" class="<?= ( $current === $page || ( 'license' === $current && 'licenses' === $page ) || ( 'payment' === $current && 'payments' === $page ) ) ? 'active' : '' ?>"><?= e( $label ) ?></a>
		<?php endforeach; ?>
	</nav>
	<form method="post" action="<?= e( url( 'logout' ) ) ?>" class="logout">
		<?= csrf_field() ?>
		<span class="who"><?= e( $admin['username'] ) ?></span>
		<button type="submit" class="btn btn-ghost btn-sm">Sign out</button>
	</form>
</header>
<main class="container">
	<?php foreach ( $flashes as $f ) : ?>
		<div class="alert alert-<?= e( $f['type'] ) ?>"><?= e( $f['message'] ) ?></div>
	<?php endforeach; ?>
	<?= $content ?>
</main>
<footer class="footer">TST MCP · MCP by Tricky Soft Tech · <a href="https://mcp.trickysofttech.com" rel="noopener">mcp.trickysofttech.com</a> · All dates UTC</footer>
</body>
</html>
