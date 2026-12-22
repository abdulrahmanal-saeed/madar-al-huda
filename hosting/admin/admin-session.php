<?php
declare(strict_types=1);

/*
 * The dashboard's sign-in session, in one place: index.php opens it for pages, and the private screen preview (m4-screen.php)
 * opens the same one read-only for the files of the preview, so that many requests at once do not wait for each other.
 */

const SESSION_LIFETIME = 28800;
const SESSION_IDLE = 7200;

function adminSessionStart(bool $readOnly = false): void
{
    // Sessions live in the private storage folder with the same lifetime as a sign-in, so shared-hosting cleanup cannot end
    // them early and an open login page does not go stale after the host's default 24 minutes.
    try {
        $sessionDir = storage() . '/sessions';
        if (!is_dir($sessionDir)) {
            @mkdir($sessionDir, 0700);
        }
        if (is_dir($sessionDir) && !is_link($sessionDir) && is_writable($sessionDir)) {
            session_save_path($sessionDir);
        }
    } catch (Throwable) {
        // Fall back to the host's session folder.
    }
    ini_set('session.gc_maxlifetime', (string) SESSION_LIFETIME);
    session_name('MADARADMIN');
    session_start([
        'use_strict_mode' => true,
        'use_only_cookies' => true,
        'cookie_secure' => true,
        'cookie_httponly' => true,
        // Lax is required so the session cookie is sent on Google's top-level OAuth callback redirect.
        // CSRF protection remains enforced via POST tokens + SameSite is still not None.
        'cookie_samesite' => 'Lax',
        'cookie_path' => '/admin/',
    ] + ($readOnly ? ['read_and_close' => true] : []));
}

/** True while the sign-in is neither too old nor idle. */
function adminSessionActive(): bool
{
    return isset($_SESSION['signed_at'], $_SESSION['seen_at']) &&
        $_SESSION['signed_at'] >= time() - SESSION_LIFETIME &&
        $_SESSION['seen_at'] >= time() - SESSION_IDLE;
}
