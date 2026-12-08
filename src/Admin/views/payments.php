<?php
/** @var array $rows @var string $status */
use function TstLicense\Admin\{e, url, status_class};
use TstLicense\Admin\LicenseAdmin;
?>
<h1>Payments</h1>
<nav class="tabs">
	<?php foreach ( array( 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All' ) as $k => $label ) : ?>
		<a class="<?= $k === $status ? 'active' : '' ?>" href="<?= e( url( 'payments', array( 'status' => $k ) ) ) ?>"><?= e( $label ) ?></a>
	<?php endforeach; ?>
</nav>
<section class="card">
	<?php if ( ! $rows ) : ?>
		<p class="muted">Nothing here.</p>
	<?php else : ?>
		<table>
			<thead><tr><th>#</th><th>Customer</th><th>License</th><th>Method</th><th>Proof</th><th>Status</th><th>Received</th><th></th></tr></thead>
			<tbody>
			<?php foreach ( $rows as $p ) : ?>
				<tr>
					<td><?= (int) $p['id'] ?></td>
					<td><?= e( $p['customer_name'] ) ?><div class="muted small"><?= e( $p['customer_email'] ) ?></div></td>
					<td><a class="mono" href="<?= e( url( 'license', array( 'id' => $p['license_id'] ) ) ) ?>"><?= e( $p['license_key'] ) ?></a></td>
					<td><?= e( LicenseAdmin::METHODS[ $p['method'] ] ?? $p['method'] ) ?></td>
					<td><?= $p['proof_file'] ? 'Screenshot' : '<span class="muted">Note</span>' ?></td>
					<td><span class="<?= e( status_class( $p['status'] ) ) ?>"><?= e( $p['status'] ) ?></span></td>
					<td><?= e( $p['created_at'] ) ?></td>
					<td><a class="btn btn-sm <?= 'pending' === $p['status'] ? 'btn-primary' : 'btn-ghost' ?>" href="<?= e( url( 'payment', array( 'id' => $p['id'] ) ) ) ?>"><?= 'pending' === $p['status'] ? 'Review' : 'Open' ?></a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</section>
