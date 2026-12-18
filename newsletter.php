<?php

defined('ABSPATH') || exit;

const WPTS_NEWSLETTER_DEFAULT = false;
const WPTS_NEWSLETTER_CRON = 'wpts_schulungen_newsletter_cron';

function wpts_newsletter_enabled() {
    return (bool) get_option('wpts_schulungen_newsletter_enabled', WPTS_NEWSLETTER_DEFAULT);
}

function wpts_newsletter_tables() {
    global $wpdb;
    return [$wpdb->prefix . 'wpts_training_subscribers', $wpdb->prefix . 'wpts_training_announcements'];
}

function wpts_newsletter_schema($collation) {
    [$subscribers, $announcements] = wpts_newsletter_tables();
    dbDelta("CREATE TABLE $subscribers (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        email varchar(254) NOT NULL,
        email_hash char(64) NOT NULL,
        token char(64) NOT NULL,
        requested_at datetime NOT NULL,
        confirmed_at datetime DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY email_hash (email_hash),
        UNIQUE KEY token (token)
    ) ENGINE=InnoDB $collation;");
    dbDelta("CREATE TABLE $announcements (
        course_id bigint(20) unsigned NOT NULL,
        queued_at datetime NOT NULL,
        page_url text NOT NULL,
        cursor_id bigint(20) unsigned NOT NULL DEFAULT 0,
        attempts smallint(5) unsigned NOT NULL DEFAULT 0,
        done tinyint(1) unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY  (course_id),
        KEY done (done)
    ) ENGINE=InnoDB $collation;");
}

function wpts_newsletter_link($action, $token) {
    return add_query_arg(['action' => 'wpts_training_subscription', 'mode' => $action, 'token' => $token], admin_url('admin-post.php'));
}

function wpts_newsletter_signup($email) {
    global $wpdb;
    [$subscribers] = wpts_newsletter_tables();
    $hash = hash('sha256', $email);
    $token = bin2hex(random_bytes(32));
    $now = gmdate('Y-m-d H:i:s');
    $existing = $wpdb->get_row($wpdb->prepare("SELECT id, confirmed_at FROM $subscribers WHERE email_hash = %s", $hash));
    if ($existing) {
        if ($existing->confirmed_at) {
            return true;
        }
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE $subscribers SET token = %s, requested_at = %s WHERE id = %d AND confirmed_at IS NULL AND requested_at <= %s",
            $token, $now, $existing->id, gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS)
        ));
    } else {
        $changed = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $subscribers (email,email_hash,token,requested_at) VALUES (%s,%s,%s,%s)",
            $email, $hash, $token, $now
        ));
    }
    if ($changed !== 1) {
        return $changed !== false;
    }

    $body = "Möchten Sie benachrichtigt werden, wenn eine neue Schulung veröffentlicht wird?\n\n"
        . 'E-Mail-Adresse bestätigen: ' . wpts_newsletter_link('confirm', $token)
        . "\n\nDer Link gilt sieben Tage. Wenn Sie sich nicht angemeldet haben, ignorieren Sie diese E-Mail.";
    if (wpts_schulungen_mail($email, 'Bitte bestätigen: Keine Schulungen verpassen', $body)) {
        return true;
    }
    $wpdb->delete($subscribers, ['token' => $token, 'confirmed_at' => null]);
    return false;
}

function wpts_newsletter_handle_signup() {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !wpts_newsletter_enabled()) {
        wp_die('Die Anmeldung zum Schulungsverteiler ist derzeit nicht verfügbar.', '', ['response' => 403]);
    }
    $input = wp_unslash($_POST);
    $admin = ($input['source'] ?? '') === 'admin';
    if ($admin && !current_user_can('manage_options')) {
        wp_die('Keine Berechtigung.', '', ['response' => 403]);
    }
    $nonce_action = $admin ? 'wpts_newsletter_admin_add' : 'wpts_newsletter_signup';
    if (!wp_verify_nonce(wpts_schulungen_text($input, '_wpnonce'), $nonce_action)) {
        wp_die('Bitte laden Sie das Formular neu.', '', ['response' => 403]);
    }
    $email = strtolower(wpts_schulungen_text($input, 'email'));
    if (strlen($email) > 254 || !is_email($email)) {
        wp_die('Bitte geben Sie eine gültige E-Mail-Adresse ein.', '', ['back_link' => true, 'response' => 400]);
    }
    if (!$admin) {
        $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));
        $key = 'wpts_sub_' . hash_hmac('sha256', $ip, wp_salt('nonce'));
        $attempts = (int) get_transient($key);
        if ($attempts >= 5) {
            wp_die('Zu viele Anfragen. Bitte versuchen Sie es später erneut.', '', ['back_link' => true, 'response' => 429]);
        }
        set_transient($key, $attempts + 1, 15 * MINUTE_IN_SECONDS);
        $url = wp_get_referer() ?: home_url('/');
    } else {
        $url = wpts_schulungen_admin_url(['newsletter' => 1]);
    }
    $sent = wpts_newsletter_signup($email);
    wp_safe_redirect(add_query_arg('wpts_newsletter', $admin && !$sent ? 'failed' : 'check', $url));
    exit;
}
add_action('admin_post_wpts_training_signup', 'wpts_newsletter_handle_signup');
add_action('admin_post_nopriv_wpts_training_signup', 'wpts_newsletter_handle_signup');

function wpts_newsletter_handle_link() {
    global $wpdb;
    [$subscribers] = wpts_newsletter_tables();
    $input = wp_unslash($_GET);
    $token = wpts_schulungen_text($input, 'token');
    $mode = wpts_schulungen_text($input, 'mode');
    if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !in_array($mode, ['confirm', 'stop'], true)) {
        wp_die('Dieser Link ist ungültig.', '', ['response' => 404]);
    }
    $subscriber = $wpdb->get_row($wpdb->prepare("SELECT id,requested_at,confirmed_at FROM $subscribers WHERE token = %s", $token));
    if (!$subscriber || ($mode === 'confirm' && !$subscriber->confirmed_at && $subscriber->requested_at < gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS))) {
        wp_die('Dieser Link ist ungültig oder abgelaufen.', '', ['response' => 404]);
    }
    $confirm = $mode === 'confirm';
    $label = $confirm ? 'E-Mail-Adresse bestätigen' : 'Schulungsbenachrichtigungen abbestellen';
    nocache_headers();
    header('Referrer-Policy: no-referrer');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        $form = '<form method="post" action="' . esc_url(wpts_newsletter_link($mode, $token)) . '">'
            . wp_nonce_field('wpts_sub_' . $mode . '_' . $token, '_wpnonce', false, false)
            . '<button type="submit">' . esc_html($label) . '</button></form>';
        wp_die($form, $label, ['response' => 200]);
    }
    check_admin_referer('wpts_sub_' . $mode . '_' . $token);
    $result = $confirm
        ? $wpdb->query($wpdb->prepare("UPDATE $subscribers SET confirmed_at = %s WHERE token = %s AND confirmed_at IS NULL", gmdate('Y-m-d H:i:s'), $token))
        : $wpdb->delete($subscribers, ['token' => $token]);
    if ($result === false) {
        wp_die('Die Anfrage konnte nicht gespeichert werden. Bitte versuchen Sie es erneut.', '', ['response' => 503]);
    }
    wp_die($confirm ? 'Ihre Anmeldung zum Schulungsverteiler ist bestätigt.' : 'Sie sind abgemeldet und erhalten keine weiteren Schulungsbenachrichtigungen.', $label, ['response' => 200]);
}
add_action('admin_post_wpts_training_subscription', 'wpts_newsletter_handle_link');
add_action('admin_post_nopriv_wpts_training_subscription', 'wpts_newsletter_handle_link');

function wpts_newsletter_form() {
    if (!wpts_newsletter_enabled()) {
        return '';
    }
    if (is_singular() && get_queried_object_id() && !get_option('wpts_newsletter_page')) {
        add_option('wpts_newsletter_page', get_queried_object_id(), '', false);
    }
    ob_start();
    ?>
    <section class="wpts-newsletter">
        <h2>Keine Schulungen verpassen</h2>
        <p>Wir informieren Sie per E-Mail, sobald eine neue Schulung veröffentlicht wird. Sie können sich jederzeit wieder abmelden.</p>
        <?php if (($_GET['wpts_newsletter'] ?? '') === 'check') : ?>
            <p role="status"><strong>Bitte prüfen Sie Ihr Postfach. Falls die Adresse noch nicht bestätigt ist, erhalten Sie einen Bestätigungslink.</strong></p>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('wpts_newsletter_signup'); ?>
            <input type="hidden" name="action" value="wpts_training_signup">
            <label>E-Mail-Adresse <input type="email" name="email" autocomplete="email" maxlength="254" required></label>
            <button type="submit">Benachrichtigungen abonnieren</button>
        </form>
        <?php if (get_privacy_policy_url()) : ?><p><a href="<?php echo esc_url(get_privacy_policy_url()); ?>">Datenschutzerklärung</a></p><?php endif; ?>
    </section>
    <?php
    return ob_get_clean();
}

function wpts_newsletter_enqueue($course_id, $starts_at) {
    global $wpdb;
    [, $announcements] = wpts_newsletter_tables();
    $page_id = (int) get_option('wpts_newsletter_page');
    $page_url = $page_id ? get_permalink($page_id) : false;
    return $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO $announcements (course_id,queued_at,page_url,done) VALUES (%d,%s,%s,%d)",
        $course_id, gmdate('Y-m-d H:i:s'), $page_url ?: home_url('/'),
        (int) (!wpts_newsletter_enabled() || $starts_at <= gmdate('Y-m-d H:i:s'))
    )) !== false;
}

add_action('init', function () {
    if (!wp_next_scheduled(WPTS_NEWSLETTER_CRON)) {
        wp_schedule_event(time() + MINUTE_IN_SECONDS, 'wpts_training_newsletter_interval', WPTS_NEWSLETTER_CRON);
    }
});
add_filter('cron_schedules', function ($schedules) {
    $schedules['wpts_training_newsletter_interval'] = ['interval' => 5 * MINUTE_IN_SECONDS, 'display' => 'Schulungsverteiler: alle fünf Minuten'];
    return $schedules;
});

function wpts_newsletter_run() {
    global $wpdb;
    [$subscribers, $announcements] = wpts_newsletter_tables();
    [$courses] = wpts_schulungen_tables();
    $lock = 'wpts_newsletter_' . md5(DB_NAME . ':' . $announcements);
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') {
        return;
    }
    try {
        $wpdb->query($wpdb->prepare("DELETE FROM $subscribers WHERE confirmed_at IS NULL AND requested_at < %s", gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS)));
        $deadline = microtime(true) + 10;
        for ($i = 0; $i < 25 && microtime(true) < $deadline; $i++) {
            if (!wpts_newsletter_enabled()) {
                break;
            }
            $job = $wpdb->get_row("SELECT * FROM $announcements WHERE done = 0 ORDER BY queued_at,course_id LIMIT 1");
            if (!$job) {
                break;
            }
            $course = $wpdb->get_row($wpdb->prepare("SELECT title,starts_at,ends_at,published FROM $courses WHERE id = %d", $job->course_id));
            if ($wpdb->last_error) {
                break;
            }
            if (!$course || !$course->published || $course->starts_at <= gmdate('Y-m-d H:i:s')) {
                $wpdb->update($announcements, ['done' => 1], ['course_id' => $job->course_id]);
                continue;
            }
            $person = $wpdb->get_row($wpdb->prepare(
                "SELECT id,email,token FROM $subscribers WHERE id > %d AND confirmed_at <= %s ORDER BY id LIMIT 1",
                $job->cursor_id, $job->queued_at
            ));
            if ($wpdb->last_error) {
                break;
            }
            if (!$person) {
                $wpdb->update($announcements, ['done' => 1], ['course_id' => $job->course_id]);
                continue;
            }
            $body = "Eine neue Schulung ist online:\n\n" . $course->title . "\n" . wpts_schulungen_when($course)
                . "\n\nZur Schulungsübersicht: " . $job->page_url
                . "\n\nBenachrichtigungen abbestellen: " . wpts_newsletter_link('stop', $person->token);
            $sent = wpts_schulungen_mail($person->email, 'Neue Schulung: ' . $course->title, $body);
            $progress = $sent || $job->attempts >= 2
                ? ['cursor_id' => $person->id, 'attempts' => 0]
                : ['attempts' => $job->attempts + 1];
            if ($wpdb->update($announcements, $progress, ['course_id' => $job->course_id]) === false || !$sent) {
                break;
            }
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}
add_action(WPTS_NEWSLETTER_CRON, 'wpts_newsletter_run');

function wpts_newsletter_save_settings() {
    wpts_schulungen_require_mail_admin('wpts_newsletter_settings');
    $enabled = isset($_POST['enabled']);
    update_option('wpts_schulungen_newsletter_enabled', $enabled, false);
    if (!$enabled) {
        global $wpdb;
        [, $announcements] = wpts_newsletter_tables();
        $wpdb->update($announcements, ['done' => 1], ['done' => 0]);
    }
    wp_safe_redirect(wpts_schulungen_admin_url(['newsletter' => 1, 'saved' => 1]));
    exit;
}
add_action('admin_post_wpts_newsletter_settings', 'wpts_newsletter_save_settings');

function wpts_newsletter_admin() {
    global $wpdb;
    [$subscribers] = wpts_newsletter_tables();
    $offset = max(0, absint($_GET['start'] ?? 0));
    $rows = $wpdb->get_results($wpdb->prepare("SELECT email,requested_at,confirmed_at FROM $subscribers ORDER BY id DESC LIMIT 51 OFFSET %d", $offset));
    ?>
    <h2>Schulungsverteiler</h2>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('wpts_newsletter_settings'); ?>
        <input type="hidden" name="action" value="wpts_newsletter_settings">
        <p><label><input type="checkbox" name="enabled" value="1" <?php checked(wpts_newsletter_enabled()); ?>> Anmeldung unter den Schulungen anzeigen und Benachrichtigungen senden</label></p>
        <?php submit_button('Verteilereinstellungen speichern'); ?>
    </form>
    <?php if (wpts_newsletter_enabled()) : ?>
        <h3>E-Mail-Adresse hinzufügen</h3>
        <?php if (($_GET['wpts_newsletter'] ?? '') === 'check') : ?><p>Die Anfrage wurde verarbeitet. Ein neuer Eintrag wird erst nach Bestätigung aktiv.</p>
        <?php elseif (($_GET['wpts_newsletter'] ?? '') === 'failed') : ?><div class="notice notice-error inline"><p>Die Bestätigungsmail konnte nicht versendet werden. Bitte prüfen Sie die Versandeinstellungen.</p></div><?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('wpts_newsletter_admin_add'); ?>
            <input type="hidden" name="action" value="wpts_training_signup">
            <input type="hidden" name="source" value="admin">
            <label>E-Mail-Adresse <input type="email" name="email" class="regular-text" required maxlength="254"></label>
            <button type="submit" class="button">Bestätigungslink senden</button>
        </form>
    <?php endif; ?>
    <h3>Adressen im Verteiler</h3>
    <?php if (!$rows) : ?><p>Keine Einträge vorhanden.</p><?php else : ?>
        <table class="widefat striped"><thead><tr><th>E-Mail-Adresse</th><th>Status</th></tr></thead><tbody>
        <?php foreach (array_slice($rows, 0, 50) as $row) : ?>
            <tr><td><?php echo esc_html($row->email); ?></td><td><?php echo $row->confirmed_at ? 'Bestätigt' : 'Bestätigung ausstehend'; ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    <?php endif; ?>
    <p>
        <?php if ($offset > 0) : ?><a href="<?php echo esc_url(wpts_schulungen_admin_url(['newsletter' => 1, 'start' => max(0, $offset - 50)])); ?>">← Zurück</a><?php endif; ?>
        <?php if (count($rows ?? []) > 50) : ?><a href="<?php echo esc_url(wpts_schulungen_admin_url(['newsletter' => 1, 'start' => $offset + 50])); ?>">Weitere →</a><?php endif; ?>
    </p>
    <?php
}
