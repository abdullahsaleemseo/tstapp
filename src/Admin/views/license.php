<?php
/** @var array $l @var array $activations @var array $payments @var array $audit */
use function TstLicense\Admin\{e, url, csrf_field, status_class, today};
use TstLicense\Admin\LicenseAdmin;
use TstLicense\LicenseKey;
$used    = count( array_filter( $activations, static fn( $a ) => ! $a['is_dev'] ) );
$expired = null !== $l['expiry_date'] && $l['expiry_date'] < today();
$id      = (int) $l['id'];
?>
<div class="page-head">
	<div>
		<h1 class="mono"><?= e( $l['license_key'] ) ?> <span class="<?= e( status_class( $l['status'] ) ) ?>"><?= e( $l['status'] ) ?></span></h1>
		<p class="muted"><?= e( $l['customer_name'] ) ?> · <?= e( $l['customer_email'] ) ?> · created <?= e( $l['created_at'] ) ?></p>
	</div>
	<button type="button" class="btn btn-ghost" data-copy="<?= e( $l['license_key'] ) ?>">Copy key</button>
</div>

<section class="grid-3">
	<div class="card"><div class="kv"><span>Plan</span><strong><?= e( ucfirst( $l['plan'] ) ) ?></strong></div><div class="kv"><span>Sites</span><strong><?= $used ?> / <?= (int) $l['site_limit'] ?></strong></div></div>
	<div class="card"><div class="kv"><span>Expiry</span><strong class="<?= $expired ? 'danger' : '' ?>"><?= e( $l['expiry_date'] ?? 'Never' ) ?></strong></div><div class="kv"><span>Status</span><strong><?= e( $l['status'] ) ?></strong></div></div>
	<div class="card actions">
		<h3>Quick actions</h3>
		<form method="post" action="<?= e( url( 'license-action' ) ) ?>" class="btn-row">
			<?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
			<?php if ( 'active' !== $l['status'] ) : ?>
				<button class="btn btn-primary" name="action" value="activate" <?= $expired ? 'disabled title="Expiry has passed: extend instead"' : '' ?>>Activate</button>
			<?php endif; ?>
			<?php if ( null !== $l['expiry_date'] && ! in_array( $l['status'], array( 'suspended', 'cancelled' ), true ) ) : ?>
				<button class="btn" name="action" value="extend_1m">+1 month</button>
				<button class="btn" name="action" value="extend_1y">+1 year</button>
			<?php endif; ?>
		</form>
		<form method="post" action="<?= e( url( 'license-action' ) ) ?>" class="btn-row killswitch">
			<?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
			<?php if ( 'suspended' !== $l['status'] && 'cancelled' !== $l['status'] ) : ?>
				<button class="btn btn-warn" name="action" value="suspend" data-confirm="Suspend <?= e( $l['license_key'] ) ?>? Every site gets &quot;suspended&quot; on its next check. You can activate it again later.">Suspend</button>
			<?php endif; ?>
			<?php if ( 'cancelled' !== $l['status'] ) : ?>
				<button class="btn btn-danger" name="action" value="cancel" data-confirm="Cancel <?= e( $l['license_key'] ) ?>? All <?= count( $activations ) ?> activated site(s) are removed and every check fails. This is the kill switch.">Cancel license</button>
			<?php endif; ?>
		</form>
	</div>
</section>

<section class="card">
	<div class="card-head"><h2>Activated sites</h2><span class="muted small"><?= $used ?> of <?= (int) $l['site_limit'] ?> slots used<?= count( $activations ) > $used ? ' · development sites do not use a slot' : '' ?></span></div>
	<?php if ( ! $activations ) : ?>
		<p class="muted">No site is activated.</p>
	<?php else : ?>
		<table>
			<thead><tr><th>Domain</th><th>Activated</th><th>Last check</th><th></th></tr></thead>
			<tbody>
			<?php foreach ( $activations as $a ) : ?>
				<tr>
					<td><span class="mono"><?= e( $a['domain'] ) ?></span><?= $a['is_dev'] ? ' <span class="badge">dev</span>' : '' ?></td>
					<td><?= e( $a['activated_at'] ) ?></td>
					<td><?= e( $a['last_check_at'] ?? '–' ) ?></td>
					<td class="right">
						<form method="post" action="<?= e( url( 'free-site' ) ) ?>">
							<?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="activation_id" value="<?= (int) $a['id'] ?>">
							<button class="btn btn-sm btn-ghost" data-confirm="Remove <?= e( $a['domain'] ) ?> and free its slot? The site must activate again to keep working.">Free slot</button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</section>

<section class="grid-2">
	<div class="card">
		<h2>Payments</h2>
		<?php if ( ! $payments ) : ?>
			<p class="muted">No payments recorded.</p>
		<?php else : ?>
			<table>
				<thead><tr><th>#</th><th>Method</th><th>Status</th><th>Date</th><th></th></tr></thead>
				<tbody>
				<?php foreach ( $payments as $p ) : ?>
					<tr>
						<td><?= (int) $p['id'] ?></td>
						<td><?= e( LicenseAdmin::METHODS[ $p['method'] ] ?? $p['method'] ) ?><?= $p['proof_file'] ? ' · screenshot' : '' ?></td>
						<td><span class="<?= e( status_class( $p['status'] ) ) ?>"><?= e( $p['status'] ) ?></span></td>
						<td><?= e( $p['created_at'] ) ?></td>
						<td><a href="<?= e( url( 'payment', array( 'id' => $p['id'] ) ) ) ?>">Open</a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<h3>Record a payment</h3>
		<form method="post" action="<?= e( url( 'payment-add' ) ) ?>" enctype="multipart/form-data" class="form">
			<?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
			<label>Method
				<select name="method" required>
					<option value="">Choose…</option>
					<?php foreach ( LicenseAdmin::METHODS as $k => $v ) : ?><option value="<?= e( $k ) ?>"><?= e( $v ) ?></option><?php endforeach; ?>
				</select>
			</label>
			<label>Screenshot <span class="muted small">PNG, JPG, WebP or PDF</span><input type="file" name="proof" accept="image/png,image/jpeg,image/webp,application/pdf"></label>
			<label>Reference / note <textarea name="note" rows="2" maxlength="2000" placeholder="Transaction ID, amount, sender…"></textarea></label>
			<button class="btn" type="submit">Save payment</button>
		</form>
	</div>

	<div class="card">
		<h2>Edit license</h2>
		<form method="post" action="<?= e( url( 'license-update' ) ) ?>" class="form" data-plan-form>
			<?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
			<label>Customer name <input name="name" value="<?= e( $l['customer_name'] ) ?>" required maxlength="190"></label>
			<label>Customer email <input type="email" name="email" value="<?= e( $l['customer_email'] ) ?>" required maxlength="190"></label>
			<label>Plan
				<select name="plan" required data-plan>
					<?php foreach ( LicenseKey::PLANS as $plan => $n ) : ?>
						<option value="<?= e( $plan ) ?>" <?= $plan === $l['plan'] ? 'selected' : '' ?>><?= e( ucfirst( $plan ) ) ?> <?= null === $n ? '(manual)' : "($n site" . ( 1 === $n ? '' : 's' ) . ')' ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label data-custom-limit>Site limit (custom plan) <input type="number" name="site_limit" min="1" max="100000" value="<?= (int) $l['site_limit'] ?>"></label>
			<label>Expiry date <input type="date" name="expiry_date" value="<?= e( $l['expiry_date'] ?? '' ) ?>"></label>
			<label class="check"><input type="checkbox" name="no_expiry" value="1" <?= null === $l['expiry_date'] ? 'checked' : '' ?>> Never expires</label>
			<button class="btn" type="submit">Save changes</button>
		</form>
	</div>
</section>

<section class="card">
	<h2>History</h2>
	<?php if ( ! $audit ) : ?>
		<p class="muted">No admin changes recorded.</p>
	<?php else : ?>
		<table class="compact">
			<thead><tr><th>When</th><th>Admin</th><th>Action</th><th>Details</th></tr></thead>
			<tbody>
			<?php foreach ( $audit as $a ) : ?>
				<tr><td><?= e( $a['created_at'] ) ?></td><td><?= e( $a['username'] ?? '–' ) ?></td><td><?= e( str_replace( '_', ' ', $a['action'] ) ) ?></td><td><?= e( $a['details'] ) ?></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</section>
