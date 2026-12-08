<?php
/** @var array $rows @var string $search @var string $status @var string $filter @var int $page @var int $total @var int $per */
use function TstLicense\Admin\{e, url};
use TstLicense\Admin\LicenseAdmin;
$pages = max( 1, (int) ceil( $total / $per ) );
?>
<div class="page-head"><h1>Licenses</h1><a class="btn btn-primary" href="<?= e( url( 'create' ) ) ?>">New license</a></div>
<form method="get" class="filters">
	<input type="hidden" name="p" value="licenses">
	<input type="search" name="q" value="<?= e( $search ) ?>" placeholder="Key, email, name or domain" maxlength="100">
	<select name="status">
		<option value="">Any status</option>
		<?php foreach ( LicenseAdmin::STATUSES as $s ) : ?>
			<option value="<?= e( $s ) ?>" <?= $s === $status ? 'selected' : '' ?>><?= e( ucfirst( $s ) ) ?></option>
		<?php endforeach; ?>
	</select>
	<select name="filter">
		<option value="">All dates</option>
		<option value="expiring" <?= 'expiring' === $filter ? 'selected' : '' ?>>Expiring soon</option>
	</select>
	<button class="btn" type="submit">Filter</button>
</form>
<section class="card">
	<p class="muted small"><?= $total ?> license<?= 1 === $total ? '' : 's' ?></p>
	<?php if ( $rows ) : ?>
		<table>
			<thead><tr><th>Key</th><th>Customer</th><th>Plan</th><th>Sites</th><th>Status</th><th>Expiry</th></tr></thead>
			<tbody><?php foreach ( $rows as $r ) { require __DIR__ . '/_license_row.php'; } ?></tbody>
		</table>
	<?php else : ?>
		<p class="muted">No licenses match.</p>
	<?php endif; ?>
	<?php if ( $pages > 1 ) : ?>
		<nav class="pager">
			<?php for ( $i = 1; $i <= $pages; $i++ ) : ?>
				<a class="<?= $i === $page ? 'active' : '' ?>" href="<?= e( url( 'licenses', array( 'q' => $search, 'status' => $status, 'filter' => $filter, 'page' => $i ) ) ) ?>"><?= $i ?></a>
			<?php endfor; ?>
		</nav>
	<?php endif; ?>
</section>
