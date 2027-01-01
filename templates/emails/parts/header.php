<?php
/**
 * ActivityPub E-Mail template header.
 *
 * The styles of all emails are in the `<head>`: some mail clients, like Gmail, ignore a
 * `<style>` element in the body. They also only know `column-gap`, not `gap`.
 *
 * @package Activitypub
 */

?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php echo esc_attr( get_bloginfo( 'charset' ) ); ?>">
<style>
	body {
		font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
		font-size: 16px;
		line-height: 1.5;
		color: #222;
		background-color: #ffffff;
		margin: 0;
		padding: 0;
	}
	@media only screen and (max-width: 599px) {
		body {
			background-color: #f9f9f9 !important;
		}
	}
	.container {
		max-width: 600px;
		margin: 20px auto;
		padding: 20px;
		background-color: #f9f9f9;
		border-radius: 8px;
		box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
	}
	@media only screen and (max-width: 599px) {
		.container {
			border-radius: 0 !important;
			box-shadow: none !important;
			margin: 0 !important;
		}
	}
	img {
		max-width: 100%;
		height: auto;
	}
	h1 {
		font-size: 20px;
		margin-bottom: 16px;
	}
	a.button {
		display: inline-block;
		background-color: #2271b1;
		color: #ffffff !important;
		text-decoration: none;
		padding: 10px 16px;
		border-radius: 4px;
		font-weight: bold;
		margin: 10px 0;
	}
	.footer {
		font-size: 13px;
		color: #777;
		margin-top: 30px;
	}

	/* New follower. */
	.card {
		background: #fff;
		border-radius: 8px;
		overflow: hidden;
		box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
	}
	.card-header {
		width: 100%;
		height: 120px;
		background-color: #ccc;
		background-size: cover;
		background-position: center;
	}
	.card-body {
		display: flex;
		column-gap: 16px;
		align-items: flex-start;
		padding: 16px;
	}
	.card-body > img {
		border-radius: 50%;
		width: 64px;
		height: 64px;
		flex-shrink: 0;
	}
	.card-content {
		flex: 1;
	}
	.card-content h2 {
		font-size: 18px;
		margin: 0 0 4px;
	}
	.card-content p {
		margin: 0 0 8px;
	}

	<?php
	// The post of a direct message or mention.
	if ( isset( $args['activity']['object'] ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.Security.EscapeOutput.OutputNotEscaped
		echo file_get_contents( ACTIVITYPUB_PLUGIN_DIR . 'assets/css/activitypub-embed.css' );
	}
	?>

	/* Stats report. */
	.stats-grid {
		display: flex;
		flex-wrap: wrap;
		column-gap: 12px;
		/* The tiles space the rows with their bottom margin, the last row's is taken back here. */
		margin: 20px 0 -12px;
	}
	.stats-grid .stat {
		flex: 1 1 calc(50% - 6px);
		min-width: 100px;
		background: #fff;
		border-radius: 8px;
		padding: 14px;
		margin-bottom: 12px;
		text-align: center;
		box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
	}
	.stats-grid .stat-value {
		display: block;
		font-size: 28px;
		font-weight: 700;
		color: #1d2327;
		line-height: 1.2;
	}
	.stats-grid .stat-label {
		display: block;
		font-size: 13px;
		color: #50575e;
		margin-top: 4px;
	}
	.info-box {
		background: #fff;
		border-radius: 8px;
		padding: 16px;
		margin: 20px 0;
		box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
	}
	.info-box h3 {
		margin: 0 0 8px;
		font-size: 16px;
		color: #1d2327;
	}
	.info-box p {
		margin: 0;
		font-size: 14px;
		color: #50575e;
	}
	.follower-change {
		font-size: 24px;
		font-weight: 700;
		color: #00a32a;
		margin: 4px 0 8px;
	}
	.follower-change.negative {
		color: #d63638;
	}
	.top-posts ol {
		margin: 8px 0 0;
		padding-left: 20px;
	}
	.top-posts li {
		margin: 6px 0;
		font-size: 14px;
	}
	.top-posts a {
		color: #2271b1;
		text-decoration: none;
	}
	.top-posts .engagement {
		font-size: 12px;
		color: #50575e;
	}
</style>
</head>
<body>

<div class="container">
