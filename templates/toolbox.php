<?php
/**
 * Toolbox template.
 *
 * @package Activitypub
 */

$reply_intent_js = \Activitypub\get_reply_intent_js();
$quote_intent_js = \Activitypub\get_quote_intent_js();
?>

<div class="card activitypub" id="activitypub-bookmarklet">
	<h2><?php esc_html_e( 'Fediverse Bookmarklet ⁂', 'activitypub' ); ?></h2>
	<p>
		<?php esc_html_e( 'These lightweight bookmarklets make it simple to reply to or quote content on any webpage that supports ActivityPub, enhancing your interaction on the fediverse.', 'activitypub' ); ?>
	</p>
	<form>
		<h3><?php esc_html_e( 'Install Bookmarklet', 'activitypub' ); ?></h3>
		<p><?php esc_html_e( 'Drag one of these buttons to your browser’s bookmark bar. When you visit a post on another site, click it to reply to that post or to quote it from your blog.', 'activitypub' ); ?></p>
		<p class="activitypub-bookmarklet-buttons">
			<a class="activitypub-bookmarklet button" onclick="return false;" href="<?php echo esc_attr( $reply_intent_js ); ?>">
				<?php // translators: The host (domain) of the Blog. ?>
				<?php printf( esc_html__( 'Reply from %s', 'activitypub' ), esc_attr( \wp_parse_url( \home_url(), PHP_URL_HOST ) ) ); ?>
			</a>
			<a class="activitypub-bookmarklet button" onclick="return false;" href="<?php echo esc_attr( $quote_intent_js ); ?>">
				<?php // translators: The host (domain) of the Blog. ?>
				<?php printf( esc_html__( 'Quote from %s', 'activitypub' ), esc_attr( \wp_parse_url( \home_url(), PHP_URL_HOST ) ) ); ?>
			</a>
		</p>
		<div class="activitypub-bookmarklet-code-wrap" id="activitypub-bookmarklet-code-wrap">
			<p id="activitypub-bookmarklet-code-desc">
				<?php esc_html_e( 'Or create a bookmark by hand and paste this code into its URL field.', 'activitypub' ); ?>
			</p>
			<p>
				<label for="activitypub-bookmarklet-select"><?php esc_html_e( 'Bookmarklet', 'activitypub' ); ?></label>
				<select id="activitypub-bookmarklet-select" class="activitypub-bookmarklet-select">
					<option value="reply" data-code="<?php echo esc_attr( $reply_intent_js ); ?>"><?php esc_html_e( 'Reply', 'activitypub' ); ?></option>
					<option value="quote" data-code="<?php echo esc_attr( $quote_intent_js ); ?>"><?php esc_html_e( 'Quote', 'activitypub' ); ?></option>
				</select>
			</p>
			<p>
				<textarea id="activitypub-bookmarklet-code" class="large-text activitypub-bookmarklet-code" rows="6" readonly="readonly" aria-labelledby="activitypub-bookmarklet-code-desc"><?php echo esc_textarea( $reply_intent_js ); ?></textarea>
			</p>
			<p><span class="dashicons dashicons-clipboard"></span> <a href="javascript:;" class="activitypub-bookmarklet-copy" style="cursor: copy;"><?php esc_html_e( 'Copy to clipboard', 'activitypub' ); ?></a></p>
		</div>
		<script>
		jQuery( document ).ready( function( $ ) {
			var $code = $( '#activitypub-bookmarklet-code' );

			// The select decides which bookmarklet the code box and the copy link refer to.
			$( '#activitypub-bookmarklet-select' ).on( 'change', function() {
				$code.val( $( this ).find( 'option:selected' ).data( 'code' ) );
			} );

			$( '.activitypub-bookmarklet-copy' ).on( 'click', function() {
				var field = $code[0];

				field.select();
				field.setSelectionRange( 0, 99999 ); // For mobile devices.

				var reportFailure = function() {
					wp.a11y.speak( <?php echo wp_json_encode( __( 'Could not copy. Select the text in the field and copy it.', 'activitypub' ) ); ?> );
				};

				// Outside a secure context there is no Clipboard API.
				if ( ! navigator.clipboard ) {
					reportFailure();
					return;
				}

				navigator.clipboard.writeText( field.value ).then( function() {
					wp.a11y.speak( <?php echo wp_json_encode( __( 'Copied!', 'activitypub' ) ); ?> );
				}, reportFailure );
			} );
		} );
		</script>
	</form>
</div>
<div class="card activitypub" id="activitypub-share-sheet">
	<h2><?php esc_html_e( 'Fediverse Share Sheet ⁂', 'activitypub' ); ?></h2>
	<p><?php esc_html_e( 'On a phone or tablet, share a Fediverse link from any app to your blog to follow the profile or to reply to the post, the way the bookmarklets work in a desktop browser.', 'activitypub' ); ?></p>
	<h3><?php esc_html_e( 'iPhone, iPad and Mac', 'activitypub' ); ?></h3>
	<p><?php esc_html_e( 'Create a new shortcut in the Shortcuts app, turn on “Show in Share Sheet” for URLs and text, and add these actions:', 'activitypub' ); ?></p>
	<ol>
		<li><?php esc_html_e( '“Get URLs from Input”, with the Shortcut Input.', 'activitypub' ); ?></li>
		<li><?php esc_html_e( '“URL Encode”, with the URL from the first action.', 'activitypub' ); ?></li>
		<li><?php esc_html_e( '“Open URLs”, with this address followed by the encoded text:', 'activitypub' ); ?></li>
	</ol>
	<?php // add_query_arg() leaves out the "=" of an empty value, and the shared link is appended right after it. ?>
	<p><input type="url" class="large-text code" readonly="readonly" onfocus="this.select();" aria-label="<?php esc_attr_e( 'Address for the “Open URLs” action', 'activitypub' ); ?>" value="<?php echo esc_url( \add_query_arg( 'uri', '', \Activitypub\get_rest_url_by_path( 'interactions' ) ) ); ?>=" /></p>
	<p>
		<?php
		printf(
			// translators: %s: A query parameter.
			esc_html__( 'Add %s to the end of the address to quote a post instead of replying to it.', 'activitypub' ),
			'<code>&amp;intent=quote</code>'
		);
		?>
	</p>
	<h3><?php esc_html_e( 'Android', 'activitypub' ); ?></h3>
	<p><?php esc_html_e( 'Install your site as an app with a Progressive Web App plugin (PWA, SuperPWA, PWA for WP or iWorks PWA) and it shows up in the share sheet of your device. This works in Chrome and browsers based on it, and needs pretty permalinks.', 'activitypub' ); ?></p>
</div>
<div class="card activitypub" id="activitypub-intents">
	<h2><?php esc_html_e( 'Fediverse Intents ⁂', 'activitypub' ); ?></h2>
	<p><?php esc_html_e( 'A Post Intent opens the editor with a Fediverse link already filled in, so you can write about a post from Mastodon, Pixelfed or any other Fediverse server without copying the URL by hand. The bookmarklet above uses it, and you can also link to it yourself.', 'activitypub' ); ?></p>
	<h4><?php esc_html_e( 'URL', 'activitypub' ); ?></h4>
	<p><code><?php echo esc_url( \admin_url( 'post-new.php' ) ); ?></code></p>
	<h4><?php esc_html_e( 'Query parameters', 'activitypub' ); ?></h4>
	<table class="wp-list-table widefat fixed striped table-view-list">
		<thead>
			<tr>
				<th>
					<?php esc_html_e( 'Parameter', 'activitypub' ); ?>
				</th>
				<th>
					<?php esc_html_e( 'Description', 'activitypub' ); ?>
				</th>
			</tr>
		</thead>
		<tbody>
			<tr>
				<td>in_reply_to</td>
				<td><?php esc_html_e( 'The URL of the post you want to reply to. The editor opens with a Reply block for that URL, and your post federates as a reply to it.', 'activitypub' ); ?></td>
			</tr>
			<tr>
				<td>quotation_of</td>
				<td><?php esc_html_e( 'The URL of the post you want to quote. The editor opens with a Federated Quote block for that URL, and the quoted author is asked for permission.', 'activitypub' ); ?></td>
			</tr>
			<tr>
				<td>post_type</td>
				<td><?php esc_html_e( 'The post type to compose in, for example post or a custom type. Defaults to the post type WordPress would open anyway.', 'activitypub' ); ?></td>
			</tr>
		</tbody>
	</table>
	<p><?php esc_html_e( 'There might be more query parameters in the future.', 'activitypub' ); ?></p>
</div>
