<?php
/** @var array $counts @var array $payments @var array $expiring @var array $recent @var int $days */
use function TstLicense\Admin\{e, url};
use TstLicense\Admin\LicenseAdmin;
?>
<h1>Dashboard</h1>
<section class="stats">
	<a class="stat <?= $counts['pending_payments'] ? 'stat-alert' : '' ?>" href="<?= e( url( 'payments' ) ) ?>"><span class="stat-n"><?= $counts['pending_payments'] ?></span><span>Pending payments</span></a>
	<a class="stat" href="<?= e( url( 'licenses', array( 'status' => 'active' ) ) ) ?>"><span class="stat-n"><?= $counts['active'] ?></span><span>Active licenses</span></a>
	<a class="stat <?= $counts['expiring'] ? 'stat-warn' : '' ?>" href="<?= e( url( 'licenses', array( 'filter' => 'expiring' ) ) ) ?>"><span class="stat-n"><?= $counts['expiring'] ?></span><span>Expiring in <?= $days ?> days</span></a>
	<a class="stat" href="<?= e( url( 'licenses', array( 'status' => 'pending' ) ) ) ?>"><span class="stat-n"><?= $counts['pending_licenses'] ?></span><span>Pending licenses</span></a>
	<div class="stat"><span class="stat-n"><?= $counts['sites'] ?></span><span>Sites in use</span></div>
</section>

<section class="card">
	<div class="card-head"><h2>Pending payments</h2><a href="<?= e( url( 'payments' ) ) ?>">All payments</a></div>
	<?php if ( ! $payments ) : ?>
		<p class="muted">No payments are waiting for review.</p>
	<?php else : ?>
		<table>
			<thead><tr><th>#</th><th>Customer</th><th>License</th><th>Method</th><th>Proof</th><th>Received</th><th></th></tr></thead>
			<tbody>
			<?php foreach ( $payments as $p ) : ?>
				<tr>
					<td><?= (int) $p['id'] ?></td>
					<td><?= e( $p['customer_name'] ) ?><div class="muted small"><?= e( $p['customer_email'] ) ?></div></td>
					<td class="mono"><?= e( $p['license_key'] ) ?> <span class="muted small"><?= e( $p['plan'] ) ?></span></td>
					<td><?= e( LicenseAdmin::METHODS[ $p['method'] ] ?? $p['method'] ) ?></td>
					<td><?= $p['proof_file'] ? 'Screenshot' : '<span class="muted">Note only</span>' ?></td>
					<td><?= e( $p['created_at'] ) ?></td>
					<td><a class="btn btn-primary btn-sm" href="<?= e( url( 'payment', array( 'id' => $p['id'] ) ) ) ?>">Review</a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</section>

<section class="card">
	<div class="card-head"><h2>Expiring in the next <?= $days ?> days</h2><a href="<?= e( url( 'licenses', array( 'filter' => 'expiring' ) ) ) ?>">All</a></div>
	<?php if ( ! $expiring ) : ?>
		<p class="muted">No active license expires in the next <?= $days ?> days.</p>
	<?php else : ?>
		<table>
			<thead><tr><th>Key</th><th>Customer</th><th>Plan</th><th>Sites</th><th>Status</th><th>Expiry</th></tr></thead>
			<tbody><?php foreach ( $expiring as $r ) { require __DIR__ . '/_license_row.php'; } ?></tbody>
		</table>
	<?php endif; ?>
</section>

<section class="card">
	<div class="card-head"><h2>Newest licenses</h2><a href="<?= e( url( 'create' ) ) ?>" class="btn btn-primary btn-sm">New license</a></div>
	<?php if ( ! $recent ) : ?>
		<p class="muted">No licenses yet. <a href="<?= e( url( 'create' ) ) ?>">Create the first one.</a></p>
	<?php else : ?>
		<table>
			<thead><tr><th>Key</th><th>Customer</th><th>Plan</th><th>Sites</th><th>Status</th><th>Expiry</th></tr></thead>
			<tbody><?php foreach ( $recent as $r ) { require __DIR__ . '/_license_row.php'; } ?></tbody>
		</table>
	<?php endif; ?>
</section>
