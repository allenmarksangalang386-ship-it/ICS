<?php
/**
 * Official OnePass default button (Identity Button Kit).
 *
 * This app uses the server-side confidential-client flow, so the href
 * points at the local `onepass_login` endpoint, which stores the OAuth
 * state server-side and redirects to /oauth/authorize. Never build the
 * authorize URL in the browser with the client secret.
 *
 * Variables (set before including):
 *   $onepass_button_href   string (required) local sign-in endpoint URL
 *   $onepass_button_label  string (optional, default "Sign in with OnePass")
 *   $onepass_button_target string (optional, e.g. "_blank" for officer share links)
 */
?>
<a href="<?= htmlspecialchars((string)($onepass_button_href ?? '#'), ENT_QUOTES, 'UTF-8') ?>" class="onepass-btn onepass-btn--crimson"<?= !empty($onepass_button_target) ? ' target="' . htmlspecialchars((string)$onepass_button_target, ENT_QUOTES, 'UTF-8') . '" rel="noopener"' : '' ?>><img src="https://ebula.neocities.org/onepass/assets/onepass-logo.png" alt="OnePass" width="20" height="20"><span><?= htmlspecialchars((string)($onepass_button_label ?? 'Sign in with OnePass'), ENT_QUOTES, 'UTF-8') ?></span></a>
