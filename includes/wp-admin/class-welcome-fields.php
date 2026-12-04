<?php
/**
 * ActivityPub Welcome Fields Class.
 *
 * @package Activitypub
 */

namespace Activitypub\WP_Admin;

use Activitypub\Collection\Actors;

use function Activitypub\user_can_activitypub;

/**
 * Class Welcome_Fields.
 */
class Welcome_Fields {
	/**
	 * Initialize the welcome fields.
	 *
	 * @return void
	 */
	public static function init() {
		\add_action( 'load-settings_page_activitypub', array( self::class, 'register_welcome_fields' ) );

		\add_action( 'add_option_activitypub_checklist_health_check_issues', array( self::class, 'resolve_checklist' ) );
		\add_action( 'update_option_activitypub_checklist_health_check_issues', array( self::class, 'resolve_checklist' ) );
		\add_action( 'add_option_activitypub_checklist_fediverse_intro_visited', array( self::class, 'resolve_checklist' ) );
		\add_action( 'update_option_activitypub_checklist_fediverse_intro_visited', array( self::class, 'resolve_checklist' ) );
		\add_action( 'add_option_activitypub_checklist_settings_visited', array( self::class, 'resolve_checklist' ) );
		\add_action( 'update_option_activitypub_checklist_settings_visited', array( self::class, 'resolve_checklist' ) );
		\add_action( 'add_option_activitypub_checklist_profile_setup_visited', array( self::class, 'resolve_checklist' ) );
		\add_action( 'update_option_activitypub_checklist_profile_setup_visited', array( self::class, 'resolve_checklist' ) );
		\add_action( 'add_option_activitypub_checklist_blocks_visited', array( self::class, 'resolve_checklist' ) );
		\add_action( 'update_option_activitypub_checklist_blocks_visited', array( self::class, 'resolve_checklist' ) );
	}

	/**
	 * Register welcome fields.
	 *
	 * @return void
	 */
	public static function register_welcome_fields() {
		\add_settings_section(
			'activitypub_welcome_header',
			'',
			array( self::class, 'render_welcome_header_section' ),
			'activitypub_welcome'
		);

		\add_settings_section(
			'activitypub_onboarding_steps',
			'',
			array( self::class, 'render_onboarding_steps_section' ),
			'activitypub_welcome'
		);

		\add_settings_section(
			'activitypub_welcome_footer',
			'',
			array( self::class, 'render_welcome_footer_section' ),
			'activitypub_welcome'
		);

		\add_action( 'activitypub_onboarding_steps', array( self::class, 'render_step_plugin_installed' ), 10 );
		\add_action( 'activitypub_onboarding_steps', array( self::class, 'render_step_site_health' ), 20 );
		\add_action( 'activitypub_onboarding_steps', array( self::class, 'render_step_fediverse_intro' ), 30 );
		\add_action( 'activitypub_onboarding_steps', array( self::class, 'render_step_profile_mode' ), 40 );
		\add_action( 'activitypub_onboarding_steps', array( self::class, 'render_step_profile_setup' ), 50 );
		\add_action( 'activitypub_onboarding_steps', array( self::class, 'render_step_features' ), 60 );

		/*
		 * Keep track of health check issues. This is used to determine if the site health step is complete.
		 *
		 * This needs to happen after onboarding steps were registered, so that we can compare the number of completed
		 * steps with the number of registered steps.
		 */
		\update_option( 'activitypub_checklist_health_check_issues', (string) Health_Check::count_results( 'critical' ) );
	}

	/**
	 * Render welcome header section.
	 *
	 * @return void
	 */
	public static function render_welcome_header_section() {
		$completed_steps     = self::get_completed_steps_count();
		$total_steps         = self::get_total_steps_count();
		$progress_percentage = \min( 100, \round( ( $completed_steps / $total_steps ) * 100 ) );
		?>
		<div id="activitypub-welcome-checklist" class="activitypub-welcome-container">
		<div class="activitypub-welcome-header">
			<div class="activitypub-progress-circle">
				<div class="activitypub-progress-circle-content">
					<span><?php echo (int) $completed_steps; ?>/<?php echo (int) $total_steps; ?></span>
				</div>
				<svg class="activitypub-progress-ring" width="120" height="120">
					<circle class="activitypub-progress-ring-bg" cx="60" cy="60" r="54" />
					<circle class="activitypub-progress-ring-circle" cx="60" cy="60" r="54"
							stroke-dasharray="339.292"
							stroke-dashoffset="<?php echo \esc_attr( 339.292 - ( 339.292 * $progress_percentage / 100 ) ); ?>" />
				</svg>
			</div>
			<h2 class="activitypub-welcome-title"><?php \esc_html_e( 'Welcome to the Fediverse!', 'activitypub' ); ?></h2>
			<p class="activitypub-welcome-subtitle"><?php \esc_html_e( 'Get connected in just a few steps.', 'activitypub' ); ?></p>
			<?php self::render_welcome_handles(); ?>
		</div>
		<?php
	}

	/**
	 * Render the Fediverse handles of this site.
	 *
	 * Newcomers have no way of knowing their own address, so it gets a prominent
	 * spot in the welcome header, next to a button that copies it.
	 *
	 * @since 9.5.0
	 *
	 * @return void
	 */
	private static function render_welcome_handles() {
		$handles = self::get_welcome_handles();

		if ( ! $handles ) {
			return;
		}

		$copy_label = \__( 'Copy', 'activitypub' );
		?>
		<div class="activitypub-welcome-handles">
			<p class="activitypub-welcome-handles-description">
				<?php
				echo \esc_html(
					\_n(
						'This is your address in the Fediverse. Share it so people can follow you.',
						'These are your addresses in the Fediverse. Share them so people can follow you.',
						\count( $handles ),
						'activitypub'
					)
				);
				?>
			</p>
			<?php foreach ( $handles as $handle ) : ?>
				<div class="activitypub-welcome-handle">
					<label for="<?php echo \esc_attr( $handle['id'] ); ?>"><?php echo \esc_html( $handle['label'] ); ?></label>
					<input
						class="code"
						id="<?php echo \esc_attr( $handle['id'] ); ?>"
						readonly
						type="text"
						value="<?php echo \esc_attr( $handle['handle'] ); ?>"
					/>
					<button
						aria-label="<?php echo \esc_attr( $handle['copy_label'] ); ?>"
						class="button button-secondary activitypub-copy-to-clipboard"
						data-clipboard-text="<?php echo \esc_attr( $handle['handle'] ); ?>"
						data-copied-label="<?php \esc_attr_e( 'Copied!', 'activitypub' ); ?>"
						data-copy-label="<?php echo \esc_attr( $copy_label ); ?>"
						type="button"
					>
						<?php echo \esc_html( $copy_label ); ?>
					</button>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Get the Fediverse handles to show in the welcome header.
	 *
	 * Which profiles exist depends on the actor mode, so both the blog and the current
	 * user are asked whether they are enabled for ActivityPub at all.
	 *
	 * @since 9.5.0
	 *
	 * @return array[] List of handles, each with an `id`, `label`, `handle` and `copy_label` key.
	 */
	private static function get_welcome_handles() {
		$actors = array( 'blog' => Actors::BLOG_USER_ID );
		$labels = array(
			'blog' => \__( 'Blog profile', 'activitypub' ),
			'user' => \__( 'Your profile', 'activitypub' ),
		);

		// The blog actor is `0`, so an anonymous request must not ask for it twice.
		$user_id = \get_current_user_id();
		if ( Actors::BLOG_USER_ID !== $user_id ) {
			$actors['user'] = $user_id;
		}

		$handles = array();

		foreach ( $actors as $type => $actor_id ) {
			if ( ! user_can_activitypub( $actor_id ) ) {
				continue;
			}

			$actor = Actors::get_by_id( $actor_id );

			if ( \is_wp_error( $actor ) ) {
				continue;
			}

			$handle = '@' . $actor->get_webfinger();

			$handles[] = array(
				'id'         => 'activitypub-welcome-handle-' . $type,
				'label'      => $labels[ $type ],
				'handle'     => $handle,
				// Both handles can be on the page, so the button names have to tell them apart.
				'copy_label' => \sprintf(
					/* translators: %s: A Fediverse handle, for example "@blog@example.com". */
					\__( 'Copy %s to clipboard', 'activitypub' ),
					$handle
				),
			);
		}

		return $handles;
	}

	/**
	 * Get the count of completed steps.
	 *
	 * @return int Number of completed steps.
	 */
	private static function get_completed_steps_count() {
		$count = 1; // Plugin is already installed.

		// We're looking for 0 issues.
		if ( self::has_step( 'site_health' ) && '0' === \get_option( 'activitypub_checklist_health_check_issues', (string) Health_Check::count_results( 'critical' ) ) ) {
			++$count;
		}

		// Check other completed steps.
		if ( self::has_step( 'fediverse_intro' ) && '1' === \get_option( 'activitypub_checklist_fediverse_intro_visited' ) ) {
			++$count;
		}

		if ( self::has_step( 'profile_mode' ) && '1' === \get_option( 'activitypub_checklist_settings_visited' ) ) {
			++$count;
		}

		if ( self::has_step( 'profile_setup' ) && '1' === \get_option( 'activitypub_checklist_profile_setup_visited' ) ) {
			++$count;
		}

		if ( self::has_step( 'features' ) && '1' === \get_option( 'activitypub_checklist_blocks_visited' ) ) {
			++$count;
		}

		return $count;
	}

	/**
	 * Get the total number of steps.
	 *
	 * @return int Number of steps.
	 */
	private static function get_total_steps_count() {
		global $wp_filter;

		$count = 0;

		if ( isset( $wp_filter['activitypub_onboarding_steps'] ) ) {
			$pattern = '/^' . \preg_quote( self::class, '/' ) . '/';
			foreach ( $wp_filter['activitypub_onboarding_steps']->callbacks as $callbacks ) {
				$matching_keys = \preg_grep( $pattern, \array_keys( $callbacks ) );
				$count        += \count( $matching_keys );
			}
		}

		return $count;
	}

	/**
	 * Get the next incomplete step.
	 *
	 * @return string The step key, or an empty string when all steps are done.
	 */
	private static function get_next_incomplete_step() {
		if ( self::has_step( 'site_health' ) && '0' !== \get_option( 'activitypub_checklist_health_check_issues', (string) Health_Check::count_results( 'critical' ) ) ) {
			return 'site_health';
		}

		if ( self::has_step( 'fediverse_intro' ) && ! \get_option( 'activitypub_checklist_fediverse_intro_visited', false ) ) {
			return 'fediverse_intro';
		}

		if ( self::has_step( 'profile_mode' ) && ! \get_option( 'activitypub_checklist_settings_visited', false ) ) {
			return 'profile_mode';
		}

		if ( self::has_step( 'profile_setup' ) && ! \get_option( 'activitypub_checklist_profile_setup_visited', false ) ) {
			return 'profile_setup';
		}

		if ( self::has_step( 'features' ) && ! \get_option( 'activitypub_checklist_blocks_visited', false ) ) {
			return 'features';
		}

		return '';
	}

	/**
	 * Check if a step exists.
	 *
	 * @param string $step Step slug.
	 * @return bool
	 */
	private static function has_step( $step ) {
		return \has_action( 'activitypub_onboarding_steps', array( self::class, 'render_step_' . $step ) );
	}

	/**
	 * Render onboarding steps section.
	 *
	 * @return void
	 */
	public static function render_onboarding_steps_section() {
		?>
		<div class="activitypub-onboarding-steps">
			<?php
			\do_action( 'activitypub_onboarding_steps' );
			?>
		</div>
		<?php
	}

	/**
	 * Render plugin installed step.
	 *
	 * @return void
	 */
	public static function render_step_plugin_installed() {
		?>
		<div class="activitypub-onboarding-step activitypub-step-completed">
			<div class="step-indicator">
				<span class="step-icon dashicons dashicons-yes"></span>
			</div>
			<div class="step-content">
				<div class="step-text">
					<h3><?php \esc_html_e( 'Plugin installed', 'activitypub' ); ?></h3>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render site health step.
	 *
	 * @return void
	 */
	public static function render_step_site_health() {
		$health_issues = Health_Check::count_results();
		$total_issues  = $health_issues['critical'] + $health_issues['recommended'];
		$checked       = '0' === \get_option( 'activitypub_checklist_health_check_issues', (string) $health_issues['critical'] );
		$step_class    = $checked ? 'activitypub-step-completed' : '';
		$next_step     = self::get_next_incomplete_step();
		$button_class  = ( 'site_health' === $next_step ) ? 'button-primary' : 'button-secondary';
		?>
		<div class="activitypub-onboarding-step <?php echo \esc_attr( $step_class ); ?>">
			<div class="step-indicator">
				<?php if ( $checked ) : ?>
					<span class="step-icon dashicons dashicons-yes"></span>
				<?php else : ?>
					<span class="step-icon dashicons dashicons-warning"></span>
				<?php endif; ?>
			</div>
			<div class="step-content">
				<div class="step-text">
					<?php if ( ! $checked ) : ?>
						<h3><?php \esc_html_e( 'Check your site&#8217;s health', 'activitypub' ); ?></h3>
						<p>
							<?php
							echo \esc_html(
								\sprintf(
									/* translators: %d: Number of issues. */
									\_n( '%d issue needs your attention.', '%d issues need your attention.', $total_issues, 'activitypub' ),
									$total_issues
								)
							);
							?>
						</p>
					<?php else : ?>
						<h3><?php \esc_html_e( 'Your site passed the ActivityPub checks', 'activitypub' ); ?></h3>
						<?php if ( $health_issues['recommended'] ) : ?>
							<p>
								<?php
								echo \esc_html(
									\sprintf(
										/* translators: %d: Number of recommendations. */
										\_n( '%d recommendation is still open.', '%d recommendations are still open.', $health_issues['recommended'], 'activitypub' ),
										$health_issues['recommended']
									)
								);
								?>
							</p>
						<?php else : ?>
							<p><?php \esc_html_e( 'The ActivityPub checks found nothing to fix.', 'activitypub' ); ?></p>
						<?php endif; ?>
					<?php endif; ?>
				</div>
				<div class="step-action">
					<a href="<?php echo \esc_url( \admin_url( 'site-health.php' ) ); ?>" class="button <?php echo \esc_attr( $button_class ); ?>">
						<?php if ( $checked ) : ?>
							<?php \esc_html_e( 'View Site Health', 'activitypub' ); ?>
						<?php else : ?>
							<?php \esc_html_e( 'Review issues', 'activitypub' ); ?>
						<?php endif; ?>
					</a>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Fediverse-Intro step.
	 *
	 * @return void
	 */
	public static function render_step_fediverse_intro() {
		$checked      = '1' === \get_option( 'activitypub_checklist_fediverse_intro_visited', false );
		$step_class   = $checked ? 'activitypub-step-completed' : '';
		$next_step    = self::get_next_incomplete_step();
		$button_class = ( 'fediverse_intro' === $next_step ) ? 'button-primary' : 'button-secondary';
		?>
		<div class="activitypub-onboarding-step <?php echo \esc_attr( $step_class ); ?>">
			<div class="step-indicator">
				<?php if ( $checked ) : ?>
					<span class="step-icon dashicons dashicons-yes"></span>
				<?php else : ?>
					<span class="step-icon dashicons dashicons-video-alt3"></span>
				<?php endif; ?>
			</div>
			<div class="step-content">
				<div class="step-text">
					<h3><?php \esc_html_e( 'Learn about the Fediverse', 'activitypub' ); ?></h3>
					<p><?php \esc_html_e( 'Find out what the Fediverse is and why it matters.', 'activitypub' ); ?></p>
				</div>
				<div class="step-action">
					<a href="<?php echo \esc_url( \wp_nonce_url( \admin_url( 'options-general.php?page=activitypub&help-tab=getting-started#tab-link-getting-started' ), 'activitypub_help_tab' ) ); ?>" class="button <?php echo \esc_attr( $button_class ); ?>">
						<?php \esc_html_e( 'View intro', 'activitypub' ); ?>
					</a>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Profile Mode step.
	 *
	 * @return void
	 */
	public static function render_step_profile_mode() {
		$checked      = '1' === \get_option( 'activitypub_checklist_settings_visited', false );
		$step_class   = $checked ? 'activitypub-step-completed' : '';
		$next_step    = self::get_next_incomplete_step();
		$button_class = ( 'profile_mode' === $next_step ) ? 'button-primary' : 'button-secondary';
		?>
		<div class="activitypub-onboarding-step <?php echo \esc_attr( $step_class ); ?>">
			<div class="step-indicator">
				<?php if ( $checked ) : ?>
					<span class="step-icon dashicons dashicons-yes"></span>
				<?php else : ?>
					<span class="step-icon dashicons dashicons-groups"></span>
				<?php endif; ?>
			</div>
			<div class="step-content">
				<div class="step-text">
					<h3><?php \esc_html_e( 'Choose your profiles', 'activitypub' ); ?></h3>
					<p><?php \esc_html_e( 'Decide whether people can follow your authors, your blog or both.', 'activitypub' ); ?></p>
				</div>
				<div class="step-action">
					<a href="<?php echo \esc_url( \admin_url( 'options-general.php?page=activitypub&tab=settings' ) ); ?>" class="button <?php echo \esc_attr( $button_class ); ?>">
						<?php \esc_html_e( 'Choose profiles', 'activitypub' ); ?>
					</a>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Profile Setup step.
	 *
	 * @return void
	 */
	public static function render_step_profile_setup() {
		$user_can_activitypub = user_can_activitypub( \get_current_user_id() );
		$checked              = '1' === \get_option( 'activitypub_checklist_profile_setup_visited', false );
		$step_class           = $checked ? 'activitypub-step-completed' : '';
		$next_step            = self::get_next_incomplete_step();
		$button_class         = ( 'profile_setup' === $next_step ) ? 'button-primary' : 'button-secondary';
		?>
		<div class="activitypub-onboarding-step <?php echo \esc_attr( $step_class ); ?>">
			<div class="step-indicator">
				<?php if ( $checked ) : ?>
					<span class="step-icon dashicons dashicons-yes"></span>
				<?php else : ?>
					<span class="step-icon dashicons dashicons-admin-users"></span>
				<?php endif; ?>
			</div>
			<div class="step-content">
				<div class="step-text">
					<h3><?php \esc_html_e( 'Set up your public profile', 'activitypub' ); ?></h3>
					<p><?php \esc_html_e( 'Configure your display name and how you appear to others.', 'activitypub' ); ?></p>
				</div>
				<div class="step-action">
					<?php if ( true === $user_can_activitypub ) : ?>
						<a href="<?php echo \esc_url( \admin_url( '/profile.php#activitypub' ) ); ?>" class="button <?php echo \esc_attr( $button_class ); ?>">
							<?php \esc_html_e( 'Edit profile', 'activitypub' ); ?>
						</a>
					<?php elseif ( ACTIVITYPUB_BLOG_MODE === \get_option( 'activitypub_actor_mode' ) ) : ?>
						<a href="<?php echo \esc_url( \admin_url( '/options-general.php?page=activitypub&tab=blog-profile' ) ); ?>" class="button <?php echo \esc_attr( $button_class ); ?>">
							<?php \esc_html_e( 'Edit profile', 'activitypub' ); ?>
						</a>
					<?php else : ?>
						<button class="button <?php echo \esc_attr( $button_class ); ?>" disabled>
							<?php \esc_html_e( 'Edit profile', 'activitypub' ); ?>
						</button>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Features step.
	 *
	 * @return void
	 */
	public static function render_step_features() {
		$checked      = '1' === \get_option( 'activitypub_checklist_blocks_visited', false );
		$step_class   = $checked ? 'activitypub-step-completed' : '';
		$next_step    = self::get_next_incomplete_step();
		$button_class = ( 'features' === $next_step ) ? 'button-primary' : 'button-secondary';
		?>
		<div class="activitypub-onboarding-step <?php echo \esc_attr( $step_class ); ?>">
			<div class="step-indicator">
				<?php if ( $checked ) : ?>
					<span class="step-icon dashicons dashicons-yes"></span>
				<?php else : ?>
					<span class="step-icon dashicons dashicons-info"></span>
				<?php endif; ?>
			</div>
			<div class="step-content">
				<div class="step-text">
					<h3><?php \esc_html_e( 'Explore the plugin&#8217;s features', 'activitypub' ); ?></h3>
					<p><?php \esc_html_e( 'Discover blocks, privacy, and more.', 'activitypub' ); ?></p>
				</div>
				<div class="step-action">
					<a href="<?php echo \esc_url( \wp_nonce_url( \admin_url( 'options-general.php?page=activitypub&help-tab=editor-blocks#tab-link-editor-blocks' ), 'activitypub_help_tab' ) ); ?>" class="button <?php echo \esc_attr( $button_class ); ?>">
						<?php \esc_html_e( 'Explore features', 'activitypub' ); ?>
					</a>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render welcome footer section.
	 *
	 * @return void
	 */
	public static function render_welcome_footer_section() {
		?>
		</div><!-- closing welcome-container div -->
		<div class="activitypub-welcome-footer">
			<a href="<?php echo \esc_url( \wp_nonce_url( \admin_url( 'options-general.php?page=activitypub&welcome=0' ), 'activitypub_welcome' ) ); ?>" class="skip-steps-link">
				<?php \esc_html_e( 'Skip these steps', 'activitypub' ); ?>
			</a>
		</div>
		<?php
	}

	/**
	 * Resolve the welcome checklist.
	 *
	 * @return void
	 */
	public static function resolve_checklist() {
		if ( self::get_total_steps_count() === self::get_completed_steps_count() ) {
			\update_user_meta( \get_current_user_id(), 'activitypub_show_welcome_tab', 0 );
		}
	}
}
