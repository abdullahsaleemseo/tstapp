<?php
/** @var array $site @var array $bound @var ?array $candidates @var string $detect_err @var array $preview @var string $sa_email @var \TstLicense\Cloud\Principal $who */
use function TstLicense\Admin\{e, url, csrf_field};
$manage = $who->can_manage();
$num    = static fn( $n ) => number_format( (float) $n, is_float( $n ) && floor( $n ) != $n ? 2 : 0 );
?>
<div class="page-head">
	<div><h1><?= e( $site['domain'] ) ?></h1><p class="muted"><a href="<?= e( url( 'sites' ) ) ?>">← All sites</a></p></div>
	<?php if ( $manage ) : ?>
	<form method="post" action="<?= e( url( 'site-remove' ) ) ?>">
		<?= csrf_field() ?><input type="hidden" name="site_id" value="<?= (int) $site['id'] ?>">
		<button class="btn btn-ghost btn-sm" data-confirm="Remove <?= e( $site['domain'] ) ?> and its Google connections from the platform?">Remove site</button>
	</form>
	<?php endif; ?>
</div>

<div class="grid-2">
	<section class="card">
		<h2>License</h2>
		<div class="kv"><span>Key</span><strong class="mono"><?= e( substr( (string) $site['license_key'], 0, 9 ) ) ?>…</strong></div>
		<div class="kv"><span>Status</span><?= $site['verified_at'] ? '<span class="badge badge-active">verified ' . e( $site['verified_at'] ) . '</span>' : '<span class="badge badge-pending">not verified</span>' ?></div>
		<?php if ( $manage ) : ?>
		<form method="post" action="<?= e( url( 'site-verify' ) ) ?>" class="btn-row">
			<?= csrf_field() ?><input type="hidden" name="site_id" value="<?= (int) $site['id'] ?>">
			<button class="btn btn-sm"><?= $site['verified_at'] ? 'Check again' : 'Verify now' ?></button>
		</form>
		<?php endif; ?>
	</section>

	<section class="card">
		<h2>Google connections</h2>
		<?php if ( ! $bound ) : ?>
			<p class="muted">Nothing connected yet.</p>
		<?php else : ?>
			<table class="compact">
			<?php foreach ( $bound as $b ) : ?>
				<tr>
					<td><span class="badge badge-active"><?= 'gsc' === $b['kind'] ? 'Search Console' : 'GA4' ?></span></td>
					<td class="mono small"><?= e( $b['property_ref'] ) ?></td>
					<td class="right"><?php if ( $manage ) : ?>
						<form method="post" action="<?= e( url( 'unbind' ) ) ?>"><?= csrf_field() ?>
							<input type="hidden" name="site_id" value="<?= (int) $site['id'] ?>"><input type="hidden" name="gproperty_id" value="<?= (int) $b['id'] ?>">
							<button class="btn btn-ghost btn-sm" data-confirm="Disconnect this property?">Disconnect</button>
						</form>
					<?php endif; ?></td>
				</tr>
			<?php endforeach; ?>
			</table>
		<?php endif; ?>
		<?php if ( $manage ) : ?>
			<?php if ( '' === $sa_email ) : ?>
				<p class="alert alert-info">Google is not configured on the server yet.</p>
			<?php elseif ( ! $site['verified_at'] ) : ?>
				<p class="muted small">Verify the license first; then you can connect Google.</p>
			<?php else : ?>
				<p class="small">1. Add <strong class="mono"><?= e( $sa_email ) ?></strong> as a <strong>user (Restricted / Viewer)</strong> in Search Console and GA4 for <?= e( $site['domain'] ) ?> (<a href="<?= e( url( 'google' ) ) ?>">how</a>).<br>2. Then:</p>
				<a class="btn btn-sm btn-primary" href="<?= e( url( 'site', array( 'id' => $site['id'], 'detect' => 1 ) ) ) ?>">Find properties for <?= e( $site['domain'] ) ?></a>
			<?php endif; ?>
		<?php endif; ?>
	</section>
</div>

<?php if ( null !== $candidates || '' !== $detect_err ) : ?>
<section class="card">
	<h2>Properties found for <?= e( $site['domain'] ) ?></h2>
	<?php if ( '' !== $detect_err ) : ?><p class="alert alert-error"><?= e( $detect_err ) ?></p><?php endif; ?>
	<?php if ( null !== $candidates && ! $candidates['gsc'] && ! $candidates['ga4'] ) : ?>
		<p class="muted">None yet. Google can take a few minutes after you add the user. Only properties for exactly <?= e( $site['domain'] ) ?> are shown.</p>
	<?php elseif ( null !== $candidates ) : ?>
		<table>
			<thead><tr><th>Type</th><th>Property</th><th></th></tr></thead>
			<tbody>
			<?php foreach ( array( 'gsc' => 'Search Console', 'ga4' => 'GA4' ) as $kind => $label ) : foreach ( $candidates[ $kind ] as $c ) : ?>
				<tr>
					<td><?= e( $label ) ?></td>
					<td class="mono small"><?= e( $c['label'] ) ?></td>
					<td class="right"><?php if ( $c['bound'] ) : ?><span class="muted">connected</span><?php else : ?>
						<form method="post" action="<?= e( url( 'bind' ) ) ?>"><?= csrf_field() ?>
							<input type="hidden" name="site_id" value="<?= (int) $site['id'] ?>"><input type="hidden" name="kind" value="<?= e( $kind ) ?>"><input type="hidden" name="ref" value="<?= e( $c['ref'] ) ?>">
							<button class="btn btn-sm btn-primary">Connect</button>
						</form>
					<?php endif; ?></td>
				</tr>
			<?php endforeach; endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</section>
<?php endif; ?>

<?php if ( isset( $preview['gsc_total'] ) || isset( $preview['ga4'] ) ) : ?>
<section class="stats">
	<?php if ( isset( $preview['gsc_total'] ) && $preview['gsc_total']['ok'] ) : $t = $preview['gsc_total']['data']['rows'][0] ?? array( 'clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0 ); ?>
		<div class="stat"><span class="stat-n"><?= $num( $t['clicks'] ) ?></span><span>Clicks · 28 days</span></div>
		<div class="stat"><span class="stat-n"><?= $num( $t['impressions'] ) ?></span><span>Impressions</span></div>
		<div class="stat"><span class="stat-n"><?= e( round( $t['ctr'] * 100, 1 ) ) ?>%</span><span>CTR</span></div>
		<div class="stat"><span class="stat-n"><?= e( $t['position'] ) ?></span><span>Avg. position</span></div>
	<?php endif; ?>
	<?php if ( isset( $preview['ga4'] ) && $preview['ga4']['ok'] ) : $g = $preview['ga4']['data']['rows'][0] ?? array(); ?>
		<div class="stat"><span class="stat-n"><?= $num( $g['sessions'] ?? 0 ) ?></span><span>GA4 sessions · 28 days</span></div>
		<div class="stat"><span class="stat-n"><?= $num( $g['totalUsers'] ?? 0 ) ?></span><span>Users</span></div>
	<?php endif; ?>
</section>
<?php foreach ( array( 'gsc_total', 'ga4' ) as $k ) : if ( isset( $preview[ $k ] ) && ! $preview[ $k ]['ok'] ) : ?>
	<p class="alert alert-error"><?= e( $preview[ $k ]['error'] ) ?></p>
<?php endif; endforeach; ?>
<?php if ( isset( $preview['gsc_queries'] ) && $preview['gsc_queries']['ok'] ) : $q = $preview['gsc_queries']['data']; ?>
<section class="card">
	<div class="card-head"><h2>Top queries</h2><span class="muted small"><?= e( $q['start_date'] ) ?> – <?= e( $q['end_date'] ) ?> · Search Console lags 2-3 days</span></div>
	<table class="compact">
		<thead><tr><th>Query</th><th class="right">Clicks</th><th class="right">Impressions</th><th class="right">CTR</th><th class="right">Position</th></tr></thead>
		<tbody>
		<?php foreach ( $q['rows'] as $r ) : ?>
			<tr><td><?= e( $r['query'] ) ?></td><td class="right"><?= $num( $r['clicks'] ) ?></td><td class="right"><?= $num( $r['impressions'] ) ?></td><td class="right"><?= e( round( $r['ctr'] * 100, 1 ) ) ?>%</td><td class="right"><?= e( $r['position'] ) ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</section>
<?php endif; ?>
<?php endif; ?>
