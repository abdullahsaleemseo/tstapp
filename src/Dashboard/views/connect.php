<?php
/** @var array $tokens @var array $clients @var ?string $new_token @var string $base @var \TstLicense\Cloud\Principal $who @var string $agency */
use function TstLicense\Admin\{e, url, csrf_field};
?>
<div class="page-head"><div><h1>API & MCP</h1><p class="muted">Use your Google data from Claude, ChatGPT or Cursor as a second connector, next to each site's own TST MCP connector.</p></div></div>

<?php if ( null !== $new_token ) : ?>
<section class="card stat-alert">
	<h2>Your new token (shown once)</h2>
	<p class="mono"><strong><?= e( $new_token ) ?></strong></p>
	<p class="small">Copy it now and keep it secret. Anyone with it can read the Search Console / GA4 data it covers.</p>
</section>
<?php endif; ?>

<section class="card">
	<h2>Connect</h2>
	<div class="kv"><span>MCP server URL</span><strong class="mono"><?= e( $base ) ?>/mcp</strong></div>
	<div class="kv"><span>Header</span><strong class="mono">Authorization: Bearer &lt;token&gt;</strong></div>
	<div class="kv"><span>REST API</span><strong class="mono"><?= e( $base ) ?>/api/v1/sites</strong></div>
	<p class="muted small">Tools: list_sites, gsc_performance, url_inspect, ga4_report, ga4_realtime (read-only).</p>
</section>

<?php if ( $who->can_manage() ) : ?>
<div class="grid-2">
	<section class="card">
		<h2>New token</h2>
		<form method="post" action="<?= e( url( 'token-create' ) ) ?>" class="form">
			<?= csrf_field() ?><input type="hidden" name="back" value="connect">
			<label>Name <input type="text" name="name" maxlength="100" placeholder="e.g. Claude – Example Shop"></label>
			<label>Covers
				<select name="account_id">
					<?php foreach ( $clients as $c ) : ?><option value="<?= (int) $c['id'] ?>">Only client: <?= e( $c['name'] ) ?></option><?php endforeach; ?>
					<option value="<?= (int) $who->agency_id ?>">All clients of <?= e( $agency ) ?></option>
				</select>
			</label>
			<button class="btn btn-primary">Create token</button>
		</form>
	</section>
	<section class="card">
		<h2>Active tokens</h2>
		<?php if ( ! $tokens ) : ?>
			<p class="muted">None.</p>
		<?php else : ?>
			<table class="compact">
				<thead><tr><th>Name</th><th>Covers</th><th>Last used</th><th></th></tr></thead>
				<tbody>
				<?php foreach ( $tokens as $t ) : ?>
					<tr>
						<td><?= e( $t['name'] ) ?><div class="mono small muted"><?= e( $t['token_prefix'] ) ?>…</div></td>
						<td><?= 'agency' === $t['type'] ? 'All clients' : e( $t['account_name'] ) ?></td>
						<td class="small"><?= e( $t['last_used_at'] ?? 'never' ) ?></td>
						<td class="right"><form method="post" action="<?= e( url( 'token-revoke' ) ) ?>"><?= csrf_field() ?>
							<input type="hidden" name="token_id" value="<?= (int) $t['id'] ?>">
							<button class="btn btn-ghost btn-sm" data-confirm="Revoke this token? Connectors using it stop working.">Revoke</button>
						</form></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</section>
</div>
<?php endif; ?>
