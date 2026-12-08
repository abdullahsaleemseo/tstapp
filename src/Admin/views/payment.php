<?php
/** @var array $p @var bool $has_file */
use function TstLicense\Admin\{e, url, csrf_field, status_class, today, add_months};
use TstLicense\Admin\LicenseAdmin;
$is_pdf  = $has_file && str_ends_with( (string) $p['proof_file'], '.pdf' );
$expired = null !== $p['expiry_date'] && $p['expiry_date'] < today();
$base    = null === $p['expiry_date'] ? null : max( $p['expiry_date'], today() );
?>
<div class="page-head">
	<h1>Payment #<?= (int) $p['id'] ?> <span class="<?= e( status_class( $p['status'] ) ) ?>"><?= e( $p['status'] ) ?></span></h1>
	<a class="btn btn-ghost" href="<?= e( url( 'license', array( 'id' => $p['license_id'] ) ) ) ?>">Open license</a>
</div>
<section class="grid-2 payment-view">
	<div class="card proof">
		<h2>Proof</h2>
		<?php if ( ! $has_file ) : ?>
			<p class="muted">No screenshot attached.</p>
		<?php elseif ( $is_pdf ) : ?>
			<p><a class="btn" href="<?= e( url( 'file', array( 'id' => $p['id'] ) ) ) ?>" target="_blank" rel="noopener">Open PDF receipt</a></p>
		<?php else : ?>
			<a href="<?= e( url( 'file', array( 'id' => $p['id'] ) ) ) ?>" target="_blank" rel="noopener"><img src="<?= e( url( 'file', array( 'id' => $p['id'] ) ) ) ?>" alt="Payment screenshot"></a>
			<p class="muted small">Click to open full size.</p>
		<?php endif; ?>
		<?php if ( null !== $p['proof_note'] && '' !== $p['proof_note'] ) : ?>
			<h3>Note</h3><p class="note"><?= nl2br( e( $p['proof_note'] ) ) ?></p>
		<?php endif; ?>
	</div>
	<div class="card">
		<h2>Details</h2>
		<div class="kv"><span>Customer</span><strong><?= e( $p['customer_name'] ) ?></strong></div>
		<div class="kv"><span>Email</span><strong><?= e( $p['customer_email'] ) ?></strong></div>
		<div class="kv"><span>License</span><strong class="mono"><?= e( $p['license_key'] ) ?></strong></div>
		<div class="kv"><span>Plan</span><strong><?= e( ucfirst( $p['plan'] ) ) ?> (<?= (int) $p['site_limit'] ?> site<?= 1 === (int) $p['site_limit'] ? '' : 's' ?>)</strong></div>
		<div class="kv"><span>License status</span><strong><?= e( $p['license_status'] ) ?></strong></div>
		<div class="kv"><span>Expiry</span><strong class="<?= $expired ? 'danger' : '' ?>"><?= e( $p['expiry_date'] ?? 'Never' ) ?></strong></div>
		<div class="kv"><span>Method</span><strong><?= e( LicenseAdmin::METHODS[ $p['method'] ] ?? $p['method'] ) ?></strong></div>
		<div class="kv"><span>Received</span><strong><?= e( $p['created_at'] ) ?></strong></div>
		<?php if ( 'pending' !== $p['status'] ) : ?>
			<div class="kv"><span>Reviewed</span><strong><?= e( $p['reviewed_at'] ?? '–' ) ?> by <?= e( $p['reviewer'] ?? '–' ) ?></strong></div>
		<?php else : ?>
			<form method="post" action="<?= e( url( 'payment-review' ) ) ?>" class="form review">
				<?= csrf_field() ?><input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>">
				<h3>Approve and activate</h3>
				<?php if ( null === $base ) : ?>
					<input type="hidden" name="extend" value="">
					<p class="muted small">This license never expires.</p>
				<?php else : ?>
					<label class="check"><input type="radio" name="extend" value="" <?= $expired ? 'disabled' : 'checked' ?>> Keep expiry (<?= e( $p['expiry_date'] ) ?>)</label>
					<label class="check"><input type="radio" name="extend" value="1m" <?= $expired ? 'checked' : '' ?>> +1 month (to <?= e( add_months( $base, 1 ) ) ?>)</label>
					<label class="check"><input type="radio" name="extend" value="1y"> +1 year (to <?= e( add_months( $base, 12 ) ) ?>)</label>
				<?php endif; ?>
				<div class="btn-row">
					<button class="btn btn-primary" name="decision" value="approve">Approve &amp; activate</button>
					<button class="btn btn-danger" name="decision" value="reject" data-confirm="Reject payment #<?= (int) $p['id'] ?>? The license is not changed.">Reject</button>
				</div>
			</form>
		<?php endif; ?>
	</div>
</section>
