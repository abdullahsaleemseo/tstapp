<?php
/** @var string $sa_email */
use function TstLicense\Admin\e;
?>
<div class="page-head"><div><h1>Google setup</h1><p class="muted">One read-only Google account reads Search Console and GA4 for your sites. Each client's data stays in their own account.</p></div></div>
<section class="card">
	<h2>The email to add</h2>
	<?php if ( '' === $sa_email ) : ?>
		<p class="alert alert-info">Google is not configured on the server yet.</p>
	<?php else : ?>
		<p><strong class="mono"><?= e( $sa_email ) ?></strong></p>
		<p class="muted small">Same email for every site. It only gets read access, and only to the properties you add it to.</p>
	<?php endif; ?>
</section>
<div class="grid-2">
	<section class="card">
		<h2>Search Console</h2>
		<ol>
			<li>Open Search Console and choose the site's property.</li>
			<li><strong>Settings → Users and permissions → Add user</strong>.</li>
			<li>Paste the email above, permission <strong>Restricted</strong>, and add.</li>
		</ol>
	</section>
	<section class="card">
		<h2>Google Analytics 4</h2>
		<ol>
			<li>Open GA4 and choose the site's property.</li>
			<li><strong>Admin → Property access management → + → Add users</strong>.</li>
			<li>Paste the email above, role <strong>Viewer</strong>, untick "Notify", and add.</li>
		</ol>
	</section>
</div>
<section class="card">
	<h2>Then connect</h2>
	<p>Open the site in <strong>Sites</strong> and press <strong>Find properties</strong>. Only properties for exactly that site's verified domain can be connected.</p>
	<p class="muted small">What is immediate: URL inspection and GA4 realtime. What is not: Search Console clicks and rankings lag 2-3 days, and SEO changes usually take weeks to show.</p>
</section>
