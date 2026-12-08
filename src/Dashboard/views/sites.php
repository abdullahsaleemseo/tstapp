<?php
/** @var array $clients @var array $sites @var \TstLicense\Cloud\Principal $who */
use function TstLicense\Admin\{e, url, csrf_field};
$manage = $who->can_manage();
?>
<div class="page-head"><div><h1>Sites</h1><p class="muted">Each site is a WordPress install running TST MCP, verified through its license.</p></div></div>

<section class="card">
	<?php if ( ! $sites ) : ?>
		<p class="muted">No sites yet.<?= $manage ? ' Add a client, then add its site below.' : '' ?></p>
	<?php else : ?>
		<table>
			<thead><tr><th>Site</th><th>Client</th><th>License</th><th>Search Console</th><th>GA4</th></tr></thead>
			<tbody>
			<?php foreach ( $sites as $s ) :
				$kinds = array_count_values( array_column( $s['properties'], 'kind' ) ); ?>
				<tr>
					<td><a href="<?= e( url( 'site', array( 'id' => $s['id'] ) ) ) ?>"><strong><?= e( $s['domain'] ) ?></strong></a></td>
					<td><?= e( $s['client_name'] ) ?></td>
					<td><?= $s['verified_at'] ? '<span class="badge badge-active">verified</span>' : '<span class="badge badge-pending">not verified</span>' ?></td>
					<td><?= isset( $kinds['gsc'] ) ? '<span class="badge badge-active">connected</span>' : '<span class="muted">—</span>' ?></td>
					<td><?= isset( $kinds['ga4'] ) ? '<span class="badge badge-active">connected</span>' : '<span class="muted">—</span>' ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</section>

<?php if ( $manage ) : ?>
<div class="grid-2">
	<section class="card">
		<h2>Add a site</h2>
		<?php if ( ! $clients ) : ?>
			<p class="muted">Add a client first.</p>
		<?php else : ?>
		<form method="post" action="<?= e( url( 'site-add' ) ) ?>" class="form">
			<?= csrf_field() ?>
			<label>Client
				<select name="client_id" required>
					<?php foreach ( $clients as $c ) : ?><option value="<?= (int) $c['id'] ?>"><?= e( $c['name'] ) ?></option><?php endforeach; ?>
				</select>
			</label>
			<label>Site domain <input type="text" name="domain" required maxlength="253" placeholder="example.com"></label>
			<label>TST MCP license key on that site <input type="text" name="license_key" required maxlength="40" placeholder="TST-XXXX-XXXX-XXXX" class="mono"></label>
			<p class="muted small">We check with the license server that this key is active on this domain. Only a verified domain can be connected to Google data.</p>
			<button type="submit" class="btn btn-primary">Add and verify</button>
		</form>
		<?php endif; ?>
	</section>
	<section class="card">
		<h2>Clients</h2>
		<?php if ( $clients ) : ?>
			<ul><?php foreach ( $clients as $c ) : ?><li><?= e( $c['name'] ) ?></li><?php endforeach; ?></ul>
		<?php endif; ?>
		<form method="post" action="<?= e( url( 'client-create' ) ) ?>" class="form">
			<?= csrf_field() ?>
			<label>New client name <input type="text" name="name" required maxlength="190" placeholder="Client business name"></label>
			<button type="submit" class="btn">Add client</button>
		</form>
	</section>
</div>
<?php endif; ?>
