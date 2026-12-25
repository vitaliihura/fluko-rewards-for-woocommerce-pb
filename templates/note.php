<?php

/**
 * A short note about bonuses: in the registration form, in the review form
 * and under a review that brought them.
 *
 * Override by copying to yourtheme/fluko/rewards/note.php.
 *
 * @version 1.0.0
 *
 * @var string $text The note.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;
?>
<p class="fluko-rewards-note" data-fluko-style="theme"><small><?php echo esc_html($text); ?></small></p>
