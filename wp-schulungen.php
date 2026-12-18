<?php
/**
 * Plugin Name: WP Schulungen
 * Description: Schulungskalender im Backend und Online-Anmeldung per Block oder Shortcode.
 * Version: 1.1.1
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * Author: crz11880
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: wp-schulungen
 */

defined('ABSPATH') || exit;

const WPTS_SCHULUNGEN_VERSION = '1.1.1';
const WPTS_SCHULUNGEN_SCHEMA = 2;
const WPTS_SCHULUNGEN_CAP = 'wpts_manage_trainings';
const WPTS_SCHULUNGEN_ACTION = 'wpts_schulung_buchen';

function wpts_schulungen_tables() {
    global $wpdb;
    return [$wpdb->prefix . 'wpts_courses', $wpdb->prefix . 'wpts_attendees'];
}

function wpts_schulungen_activate($network_wide) {
    if ($network_wide) {
        wp_die('Bitte aktivieren Sie das Schulungsplugin pro Website und nicht für das gesamte Netzwerk.', '', ['back_link' => true]);
    }

    if (!wpts_schulungen_install_schema()) {
        wp_die('Das Schulungsplugin benötigt zwei InnoDB-Tabellen. Bitte prüfen Sie die Datenbankkonfiguration.', '', ['back_link' => true]);
    }
}
register_activation_hook(__FILE__, 'wpts_schulungen_activate');
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook(WPTS_NEWSLETTER_CRON);
});

function wpts_schulungen_install_schema() {
    global $wpdb;
    [$courses, $attendees] = wpts_schulungen_tables();
    $collation = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/upgrade.php';
    dbDelta("CREATE TABLE $courses (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        title varchar(200) NOT NULL,
        description text NOT NULL,
        image_id bigint(20) unsigned NOT NULL DEFAULT 0,
        starts_at datetime NOT NULL,
        ends_at datetime NOT NULL,
        capacity smallint(5) unsigned NOT NULL,
        platform varchar(100) NOT NULL,
        meeting_url text NOT NULL,
        delivery varchar(10) NOT NULL DEFAULT 'online',
        venue_name varchar(200) NOT NULL DEFAULT '',
        venue_address varchar(500) NOT NULL DEFAULT '',
        published tinyint(1) unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        KEY starts_at (starts_at)
    ) ENGINE=InnoDB $collation;");
    dbDelta("CREATE TABLE $attendees (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        course_id bigint(20) unsigned NOT NULL,
        name varchar(200) NOT NULL,
        email varchar(254) NOT NULL,
        email_hash char(64) NOT NULL,
        company varchar(200) NOT NULL DEFAULT '',
        address text NOT NULL,
        calendar_hash char(64) NOT NULL,
        booked_at datetime NOT NULL,
        mail_sent tinyint(1) unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        UNIQUE KEY course_email (course_id,email_hash),
        UNIQUE KEY calendar_hash (calendar_hash)
    ) ENGINE=InnoDB $collation;");

    wpts_newsletter_schema($collation);
    foreach (array_merge([$courses, $attendees], wpts_newsletter_tables()) as $table) {
        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $table));
        if (!$status || strcasecmp($status->Engine, 'InnoDB') !== 0) {
            return false;
        }
    }
    $columns = $wpdb->get_col("SHOW COLUMNS FROM $courses");
    if (array_diff(['delivery', 'venue_name', 'venue_address'], $columns)) {
        return false;
    }
    update_option('wpts_schulungen_schema', WPTS_SCHULUNGEN_SCHEMA);
    return true;
}

function wpts_schulungen_upgrade() {
    if ((int) get_option('wpts_schulungen_schema') >= WPTS_SCHULUNGEN_SCHEMA) {
        return;
    }
    global $wpdb;
    [$courses] = wpts_schulungen_tables();
    $lock = 'wpts_schema_' . md5(DB_NAME . ':' . $courses);
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
        return;
    }
    try {
        wpts_schulungen_install_schema();
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}
add_action('plugins_loaded', 'wpts_schulungen_upgrade');

function wpts_schulungen_can_manage() {
    return current_user_can('manage_options') || current_user_can(WPTS_SCHULUNGEN_CAP);
}

function wpts_schulungen_utc($value) {
    return new DateTimeImmutable($value, new DateTimeZone('UTC'));
}

function wpts_schulungen_timezone() {
    return new DateTimeZone('Europe/Berlin');
}

function wpts_schulungen_local($value) {
    return wpts_schulungen_utc($value)->setTimezone(wpts_schulungen_timezone());
}

function wpts_schulungen_when($course) {
    $start = wpts_schulungen_local($course->starts_at);
    $end = wpts_schulungen_local($course->ends_at);
    return wp_date('j. F Y, H:i', $start->getTimestamp(), wpts_schulungen_timezone()) . '–' . $end->format('H:i') . ' Uhr';
}

function wpts_schulungen_is_onsite($course) {
    return ($course->delivery ?? 'online') === 'onsite';
}

function wpts_schulungen_turnstile() {
    return wp_parse_args(get_option('wpts_schulungen_turnstile', []), ['site' => '', 'secret' => '']);
}

function wpts_schulungen_assets() {
    $url = plugin_dir_url(__FILE__);
    wp_register_style('wpts-schulungen', $url . 'frontend.css', [], WPTS_SCHULUNGEN_VERSION);
    wp_register_script('wpts-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', [], null, true);
    wp_register_script('wpts-schulungen', $url . 'frontend.js', ['wpts-turnstile'], WPTS_SCHULUNGEN_VERSION, true);
    wp_register_script('wpts-schulungen-block', $url . 'block.js', ['wp-blocks', 'wp-element', 'wp-block-editor'], WPTS_SCHULUNGEN_VERSION, true);
    register_block_type('wpts/schulungen', [
        'api_version' => 3,
        'editor_script' => 'wpts-schulungen-block',
        'render_callback' => 'wpts_schulungen_render',
        'supports' => ['html' => false],
    ]);
    add_shortcode('schulungen_termine', 'wpts_schulungen_render');
}
add_action('init', 'wpts_schulungen_assets');

function wpts_schulungen_disable_page_cache() {
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    if (!headers_sent()) {
        nocache_headers();
    }
}

add_action('template_redirect', function () {
    $post = get_queried_object();
    if (is_singular() && $post instanceof WP_Post
        && (has_shortcode($post->post_content, 'schulungen_termine') || has_block('wpts/schulungen', $post))) {
        wpts_schulungen_disable_page_cache();
    }
});

function wpts_schulungen_banner($target) {
    ob_start();
    ?>
    <section class="wpts-hero" aria-label="Schulungen für die Praxis">
        <div class="wpts-hero-copy">
            <p class="wpts-hero-label">Schulungsangebot</p>
            <h2>Schulungen für die Praxis</h2>
            <p>Entdecken Sie unsere kommenden Schulungen und melden Sie sich direkt online an.</p>
            <a href="<?php echo esc_attr('#' . $target); ?>">Termine ansehen <span aria-hidden="true">↓</span></a>
        </div>
    </section>
    <?php
    return ob_get_clean();
}

function wpts_schulungen_render($attributes = []) {
    wpts_schulungen_disable_page_cache();
    $target = wp_unique_id('wpts-termine-');
    $banner = ($attributes['banner'] ?? '') === 'yes' ? wpts_schulungen_banner($target) : '';
    $management_link = '';
    if (is_user_logged_in() && wpts_schulungen_can_manage()) {
        $management_link = '<p class="wpts-management"><a href="' . esc_url(wpts_schulungen_admin_url()) . '">Schulungen im Backend verwalten</a></p>';
    }
    wp_enqueue_style('wpts-schulungen');

    global $wpdb;
    [$courses, $attendees] = wpts_schulungen_tables();
    $results = $wpdb->get_results($wpdb->prepare(
        "SELECT c.id,c.title,c.description,c.image_id,c.starts_at,c.ends_at,c.capacity,c.platform,c.delivery,c.venue_name,c.venue_address,
                (SELECT COUNT(*) FROM $attendees a WHERE a.course_id = c.id) AS booked
         FROM $courses c WHERE c.published = 1 AND c.starts_at > %s ORDER BY c.starts_at,c.id",
        gmdate('Y-m-d H:i:s')
    ));
    $opening = $banner . '<div id="' . esc_attr($target) . '" class="wpts-training-list">' . $management_link;
    if ($wpdb->last_error) {
        return $opening . '<p>Die Schulungstermine können gerade nicht geladen werden. Bitte versuchen Sie es später noch einmal.</p></div>';
    }
    if (!$results) {
        return $opening . '<div class="wpts-empty"><h2>Aktuell sind keine Schulungstermine online</h2>'
            . '<p>Schön, dass Sie sich für unsere Schulungen interessieren! Sobald neue Termine feststehen, finden Sie sie hier. Schauen Sie gerne wieder vorbei.</p></div>'
            . wpts_newsletter_form() . '</div>';
    }
    $keys = wpts_schulungen_turnstile();
    $can_book = $keys['site'] !== '' && $keys['secret'] !== '';
    if ($can_book) {
        wp_enqueue_script('wpts-schulungen');
    }
    ob_start();
    ?>
    <div class="wpts-schulungen">
        <?php foreach ($results as $course) :
            $free = max(0, $course->capacity - $course->booked);
            $heading = wp_unique_id('wpts-kurs-');
            $booking_id = $heading . '-anmeldung';
            $image = $course->image_id ? wp_get_attachment_image($course->image_id, 'medium_large') : '';
            $onsite = wpts_schulungen_is_onsite($course);
            ?>
            <article class="wpts-course" aria-labelledby="<?php echo esc_attr($heading); ?>">
                <?php if ($image) :
                    $bookable = $free && $can_book;
                    $image_url = $bookable ? '#' . $booking_id : wp_get_attachment_url($course->image_id);
                    $image_label = ($bookable ? 'Zur Anmeldung: ' : 'Bild öffnen: ') . $course->title;
                    ?>
                    <div class="wpts-image">
                        <?php if ($image_url) : ?>
                            <a class="wpts-image-link" href="<?php echo esc_url($image_url); ?>" aria-label="<?php echo esc_attr($image_label); ?>" <?php if ($bookable) : ?>data-open-booking<?php endif; ?>><?php echo $image; ?></a>
                        <?php else : ?>
                            <?php echo $image; ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <div class="wpts-course-body">
                    <p class="wpts-date"><?php echo esc_html(wpts_schulungen_when($course) . ' · ' . ($onsite ? 'Vor Ort' : $course->platform)); ?></p>
                    <h2 id="<?php echo esc_attr($heading); ?>"><?php echo esc_html($course->title); ?></h2>
                    <p><?php echo nl2br(esc_html($course->description)); ?></p>
                    <?php if ($onsite) : ?>
                        <p><strong><?php echo esc_html($course->venue_name); ?></strong><br><?php echo nl2br(esc_html($course->venue_address)); ?></p>
                    <?php endif; ?>
                    <p class="wpts-occupancy"><?php echo esc_html(sprintf('%d von %d Plätzen belegt', $course->booked, $course->capacity)); ?></p>
                    <progress aria-label="Belegte Plätze" value="<?php echo esc_attr($course->booked); ?>" max="<?php echo esc_attr($course->capacity); ?>"></progress>
                    <?php if (!$free) : ?>
                        <p class="wpts-status">Ausgebucht</p>
                    <?php elseif (!$can_book) : ?>
                        <p>Die Online-Anmeldung ist derzeit nicht verfügbar.</p>
                    <?php else : ?>
                        <details class="wpts-booking" id="<?php echo esc_attr($booking_id); ?>">
                            <summary>Jetzt anmelden</summary>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-free="<?php echo esc_attr($free); ?>">
                                <input type="hidden" name="action" value="<?php echo esc_attr(WPTS_SCHULUNGEN_ACTION); ?>">
                                <input type="hidden" name="course_id" value="<?php echo esc_attr($course->id); ?>">
                                <div class="wpts-participants"></div>
                                <template>
                                    <fieldset>
                                        <legend></legend>
                                        <div class="wpts-fields">
                                            <label>Vorname (Pflichtfeld)<input data-field="first_name" maxlength="99" required></label>
                                            <label>Nachname (Pflichtfeld)<input data-field="last_name" maxlength="99" required></label>
                                        </div>
                                        <label>E-Mail (Pflichtfeld)<input data-field="email" type="email" maxlength="254" required></label>
                                        <label>Firma (optional)<input data-field="company" maxlength="200"></label>
                                        <label>Anschrift (optional)<textarea data-field="address" maxlength="500" rows="2"></textarea></label>
                                        <button class="wpts-remove" type="button">Person entfernen</button>
                                    </fieldset>
                                </template>
                                <button class="wpts-add" type="button">+ Person hinzufügen</button>
                                <div class="wpts-captcha" data-sitekey="<?php echo esc_attr($keys['site']); ?>"></div>
                                <?php if (get_privacy_policy_url()) : ?>
                                    <a class="wpts-privacy" href="<?php echo esc_url(get_privacy_policy_url()); ?>">Datenschutzerklärung</a>
                                <?php endif; ?>
                                <button class="wpts-submit" type="submit" disabled>Anmeldung bestätigen</button>
                                <noscript>Bitte aktivieren Sie JavaScript, um sich anzumelden.</noscript>
                            </form>
                            <p class="wpts-message" role="status" aria-live="polite"></p>
                        </details>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <?php
    return $opening . ob_get_clean() . wpts_newsletter_form() . '</div>';
}

require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/booking.php';
require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/newsletter.php';
