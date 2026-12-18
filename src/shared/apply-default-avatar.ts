/**
 * Replaces the source of an avatar that failed to load with the default avatar.
 *
 * Falls back only once: a default avatar that fails to load is not set again.
 *
 * @param img              The image that failed to load.
 * @param defaultAvatarUrl The URL of the default avatar.
 */
export function applyDefaultAvatar( img: HTMLImageElement, defaultAvatarUrl: string ): void {
	if ( img.getAttribute( 'src' ) !== defaultAvatarUrl ) {
		img.src = defaultAvatarUrl;
	}
}
