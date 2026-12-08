<?php
/** One row of a licenses table. @var array $r */
use function TstLicense\Admin\{e, url, status_class, admin_config};
$soon = 'active' === $r['status'] && null !== $r['expiry_date'] && $r['expiry_date'] <= gmdate( 'Y-m-d', strtotime( '+' . (int) admin_config()['expiring_days'] . ' days' ) );
?>
<tr>
	<td><a class="mono" href="<?= e( url( 'license', array( 'id' => $r['id'] ) ) ) ?>"><?= e( $r['license_key'] ) ?></a></td>
	<td><?= e( $r['customer_name'] ) ?><div class="muted small"><?= e( $r['customer_email'] ) ?></div></td>
	<td><?= e( ucfirst( $r['plan'] ) ) ?></td>
	<td><?= (int) $r['used'] ?> / <?= (int) $r['site_limit'] ?></td>
	<td><span class="<?= e( status_class( $r['status'] ) ) ?>"><?= e( $r['status'] ) ?></span></td>
	<td class="<?= $soon ? 'warn' : '' ?>"><?= e( $r['expiry_date'] ?? 'Never' ) ?></td>
</tr>
