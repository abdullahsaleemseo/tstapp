<?php
/** @var array $old @var string $error */
use function TstLicense\Admin\{e, url, csrf_field, add_months, today, admin_config};
use TstLicense\Admin\LicenseAdmin;
use TstLicense\LicenseKey;
$v      = static fn( string $k, string $d = '' ) => (string) ( $old[ $k ] ?? $d );
$expiry = $v( 'expiry', '1y' );
?>
<h1>New license</h1>
<p class="muted">The key (TST-XXXX-XXXX-XXXX) is generated when you save.</p>
<?php if ( '' !== $error ) : ?><div class="alert alert-error"><?= e( $error ) ?></div><?php endif; ?>
<form method="post" action="<?= e( url( 'create' ) ) ?>" enctype="multipart/form-data" class="form card form-wide" data-plan-form>
	<?= csrf_field() ?>
	<h2>Customer</h2>
	<div class="grid-2">
		<label>Name <input name="name" value="<?= e( $v( 'name' ) ) ?>" required maxlength="190" autofocus></label>
		<label>Email <input type="email" name="email" value="<?= e( $v( 'email' ) ) ?>" required maxlength="190"></label>
	</div>

	<h2>Plan</h2>
	<div class="grid-2">
		<label>Plan
			<select name="plan" required data-plan>
				<?php foreach ( LicenseKey::PLANS as $plan => $n ) : ?>
					<option value="<?= e( $plan ) ?>" <?= $plan === $v( 'plan', 'basic' ) ? 'selected' : '' ?>><?= e( ucfirst( $plan ) ) ?> <?= null === $n ? '(manual site limit)' : "($n site" . ( 1 === $n ? '' : 's' ) . ')' ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label data-custom-limit>Site limit (custom plan) <input type="number" name="site_limit" min="1" max="100000" value="<?= e( $v( 'site_limit' ) ) ?>"></label>
	</div>

	<h2>Expiry</h2>
	<div class="radios">
		<label class="check"><input type="radio" name="expiry" value="1m" <?= '1m' === $expiry ? 'checked' : '' ?>> 1 month <span class="muted small">(<?= e( add_months( today(), 1 ) ) ?>)</span></label>
		<label class="check"><input type="radio" name="expiry" value="1y" <?= '1y' === $expiry ? 'checked' : '' ?>> 1 year <span class="muted small">(<?= e( add_months( today(), 12 ) ) ?>)</span></label>
		<label class="check"><input type="radio" name="expiry" value="custom" <?= 'custom' === $expiry ? 'checked' : '' ?>> Custom date <input type="date" name="expiry_date" value="<?= e( $v( 'expiry_date' ) ) ?>" min="<?= e( today() ) ?>"></label>
		<label class="check"><input type="radio" name="expiry" value="none" <?= 'none' === $expiry ? 'checked' : '' ?>> No expiry (lifetime)</label>
	</div>

	<h2>Payment <span class="muted small">optional</span></h2>
	<div class="grid-2">
		<label>Method
			<select name="payment_method">
				<option value="">No payment yet</option>
				<?php foreach ( LicenseAdmin::METHODS as $k => $name ) : ?><option value="<?= e( $k ) ?>" <?= $k === $v( 'payment_method' ) ? 'selected' : '' ?>><?= e( $name ) ?></option><?php endforeach; ?>
			</select>
		</label>
		<label>Screenshot <span class="muted small">PNG, JPG, WebP or PDF, max <?= (int) admin_config()['max_upload_mb'] ?> MB</span><input type="file" name="proof" accept="image/png,image/jpeg,image/webp,application/pdf"></label>
	</div>
	<label>Reference / note <textarea name="payment_note" rows="2" maxlength="2000" placeholder="Transaction ID, amount, sender…"><?= e( $v( 'payment_note' ) ) ?></textarea></label>

	<label class="check"><input type="checkbox" name="activate" value="1" <?= '' !== $v( 'activate' ) ? 'checked' : '' ?>> Activate now <span class="muted small">(otherwise the license stays pending until you approve a payment; with a payment, activating marks it approved)</span></label>
	<div class="btn-row"><button class="btn btn-primary" type="submit">Create license</button><a class="btn btn-ghost" href="<?= e( url( 'dashboard' ) ) ?>">Cancel</a></div>
</form>
