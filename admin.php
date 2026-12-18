<?php

defined('ABSPATH') || exit;

function wpts_schulungen_admin_url($args = []) {
    return add_query_arg(['page' => 'wpts-schulungen'] + $args, admin_url('admin.php'));
}

function wpts_schulungen_admin_guard() {
    if (!wpts_schulungen_can_manage()) {
        wp_die('Sie haben keine Berechtigung für die Schulungsverwaltung.', '', ['response' => 403]);
    }
}

add_action('admin_menu', function () {
    if (!wpts_schulungen_can_manage()) {
        return;
    }
    $cap = current_user_can('manage_options') ? 'manage_options' : WPTS_SCHULUNGEN_CAP;
    $page = add_menu_page('Schulungen', 'Schulungen', $cap, 'wpts-schulungen', 'wpts_schulungen_admin_page', 'dashicons-calendar-alt');
    add_action('admin_print_styles-' . $page, function () {
        wp_enqueue_style(
            'wpts-schulungen-admin',
            plugins_url('admin.css', __FILE__),
            [],
            WPTS_SCHULUNGEN_VERSION
        );
    });
    add_action('load-' . $page, function () {
        if (!isset($_GET['edit'])) {
            return;
        }
        wp_enqueue_script('wpts-schulungen-venue', plugins_url('venue.js', __FILE__), [], WPTS_SCHULUNGEN_VERSION, true);
        if (current_user_can('upload_files')) {
            wp_enqueue_media();
            wp_enqueue_script('wpts-schulungen-media', plugins_url('media.js', __FILE__), ['media-editor'], WPTS_SCHULUNGEN_VERSION, true);
        }
    });
});

function wpts_schulungen_user_checkbox($user) {
    if (!current_user_can('manage_options') || !current_user_can('edit_user', $user->ID)) {
        return;
    }
    ?>
    <h2>Schulungen</h2>
    <table class="form-table"><tr>
        <th scope="row">Schulungsverwaltung</th>
        <td>
            <?php if (user_can($user, 'manage_options')) : ?>
                Administratoren dürfen Schulungen automatisch verwalten.
            <?php else : ?>
                <?php wp_nonce_field('wpts_schulungen_grant_' . $user->ID, 'wpts_schulungen_grant_nonce'); ?>
                <label><input type="checkbox" name="wpts_schulungen_grant" value="1" <?php checked($user->has_cap(WPTS_SCHULUNGEN_CAP)); ?>> Schulungen verwalten</label>
            <?php endif; ?>
        </td>
    </tr></table>
    <?php
}
add_action('edit_user_profile', 'wpts_schulungen_user_checkbox');
add_action('show_user_profile', 'wpts_schulungen_user_checkbox');

function wpts_schulungen_save_user($id) {
    if (!current_user_can('manage_options') || !current_user_can('edit_user', $id)
        || !wp_verify_nonce(wpts_schulungen_text(wp_unslash($_POST), 'wpts_schulungen_grant_nonce'), 'wpts_schulungen_grant_' . $id)) {
        return;
    }
    $user = get_userdata($id);
    if ($user && !user_can($user, 'manage_options')) {
        if (isset($_POST['wpts_schulungen_grant'])) {
            $user->add_cap(WPTS_SCHULUNGEN_CAP);
        } else {
            $user->remove_cap(WPTS_SCHULUNGEN_CAP);
        }
    }
}
add_action('edit_user_profile_update', 'wpts_schulungen_save_user');
add_action('personal_options_update', 'wpts_schulungen_save_user');

function wpts_schulungen_save_settings() {
    if (!current_user_can('manage_options')) {
        wp_die('Nur Administratoren können die Einstellungen ändern.', '', ['response' => 403]);
    }
    check_admin_referer('wpts_schulungen_settings');
    $input = wp_unslash($_POST);
    $keys = wpts_schulungen_turnstile();
    $keys['site'] = wpts_schulungen_text($input, 'site');
    $secret = wpts_schulungen_text($input, 'secret');
    if ($secret !== '') {
        $keys['secret'] = $secret;
    }
    if (isset($input['clear_keys'])) {
        $keys = ['site' => '', 'secret' => ''];
    }
    update_option('wpts_schulungen_turnstile', $keys, false);
    wp_safe_redirect(wpts_schulungen_admin_url(['settings' => 1, 'saved' => 1]));
    exit;
}
add_action('admin_post_wpts_schulungen_settings', 'wpts_schulungen_save_settings');

function wpts_schulungen_local_form_time($day, $time) {
    $value = "$day $time";
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, wpts_schulungen_timezone());
    if (!$date || $date->format('Y-m-d H:i') !== $value) {
        return null;
    }
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function wpts_schulungen_delivery_data($input) {
    $delivery = wpts_schulungen_text($input, 'delivery');
    $data = [
        'delivery' => $delivery,
        'platform' => '',
        'meeting_url' => '',
        'venue_name' => '',
        'venue_address' => '',
    ];
    if ($delivery === 'online') {
        $data['platform'] = wpts_schulungen_text($input, 'platform');
        $data['meeting_url'] = esc_url_raw(wpts_schulungen_text($input, 'meeting_url'), ['https']);
        if (!$data['platform'] || wpts_schulungen_length($data['platform']) > 100
            || wp_parse_url($data['meeting_url'], PHP_URL_SCHEME) !== 'https' || !wp_parse_url($data['meeting_url'], PHP_URL_HOST)) {
            return new WP_Error('online', 'Bitte geben Sie für eine Online-Schulung eine Plattform und einen gültigen HTTPS-Einwahllink an.');
        }
        return $data;
    }

    if ($delivery !== 'onsite') {
        return new WP_Error('delivery', 'Bitte wählen Sie „Online“ oder „Vor Ort“ aus.');
    }
    $data['venue_name'] = wpts_schulungen_text($input, 'venue_name');
    $data['venue_address'] = wpts_schulungen_text($input, 'venue_address', true);
    if (!$data['venue_name'] || !$data['venue_address']
        || wpts_schulungen_length($data['venue_name']) > 200 || wpts_schulungen_length($data['venue_address']) > 500) {
        return new WP_Error('venue', 'Bitte geben Sie den Namen und die vollständige Anschrift des Veranstaltungsorts ein.');
    }
    return $data;
}

function wpts_schulungen_save_course() {
    wpts_schulungen_admin_guard();
    check_admin_referer('wpts_schulungen_course');
    global $wpdb;
    [$courses, $attendees] = wpts_schulungen_tables();
    $input = wp_unslash($_POST);
    $id = absint(wpts_schulungen_text($input, 'id'));
    $day = wpts_schulungen_text($input, 'day');
    $delivery = wpts_schulungen_delivery_data($input);
    if (is_wp_error($delivery)) {
        wp_die(esc_html($delivery->get_error_message()), '', ['back_link' => true, 'response' => 400]);
    }
    $data = [
        'title' => wpts_schulungen_text($input, 'title'),
        'description' => wpts_schulungen_text($input, 'description', true),
        'image_id' => absint(wpts_schulungen_text($input, 'image_id')),
        'starts_at' => wpts_schulungen_local_form_time($day, wpts_schulungen_text($input, 'start')),
        'ends_at' => wpts_schulungen_local_form_time($day, wpts_schulungen_text($input, 'end')),
        'capacity' => (int) wpts_schulungen_text($input, 'capacity'),
        'published' => isset($input['published']) ? 1 : 0,
    ] + $delivery;
    if (!$data['title'] || wpts_schulungen_length($data['title']) > 200 || !$data['description']
        || wpts_schulungen_length($data['description']) > 2000 || !$data['starts_at'] || !$data['ends_at']
        || $data['starts_at'] >= $data['ends_at'] || $data['capacity'] < 1 || $data['capacity'] > 500
        || ($data['image_id'] && !wp_attachment_is_image($data['image_id']))) {
        wp_die('Bitte prüfen Sie Titel, Beschreibung, Datum, Uhrzeit, Teilnehmerzahl und Bild.', '', ['back_link' => true, 'response' => 400]);
    }

    $error = '';
    $saved = false;
    if ($wpdb->query('START TRANSACTION') !== false) {
        try {
            $written = false;
            $published_before = false;
            if (!$id) {
                $written = $wpdb->insert($courses, $data) !== false;
                $id = $wpdb->insert_id;
            } else {
                // Booking and editing both acquire this lock before checking capacity.
                $current = $wpdb->get_row($wpdb->prepare("SELECT published FROM $courses WHERE id = %d FOR UPDATE", $id));
                if ($current) {
                    $published_before = (bool) $current->published;
                    $booked = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $attendees WHERE course_id = %d", $id));
                    if ($booked !== null && $data['capacity'] < (int) $booked) {
                        $error = 'Die Teilnehmergrenze darf nicht unter der Zahl bereits gebuchter Plätze liegen.';
                    } elseif ($booked !== null) {
                        $written = $wpdb->update($courses, $data, ['id' => $id]) !== false;
                    }
                }
            }
            if ($written && (!$data['published'] || $published_before || wpts_newsletter_enqueue($id, $data['starts_at']))) {
                $saved = $wpdb->query('COMMIT') !== false;
            }
        } finally {
            if (!$saved) {
                $wpdb->query('ROLLBACK');
            }
        }
    }
    if (!$saved) {
        wp_die(esc_html($error ?: 'Die Schulung konnte nicht gespeichert werden.'), '', ['back_link' => true, 'response' => 409]);
    }
    wp_safe_redirect(wpts_schulungen_admin_url(['edit' => $id, 'saved' => 1]));
    exit;
}
add_action('admin_post_wpts_schulungen_course', 'wpts_schulungen_save_course');

function wpts_schulungen_delete_course($id, $confirmed_count) {
    global $wpdb;
    [$courses, $attendees] = wpts_schulungen_tables();
    $failure = new WP_Error('database', 'Die Schulung konnte nicht gelöscht werden.');
    if ($wpdb->query('START TRANSACTION') === false) {
        return $failure;
    }
    $committed = false;
    try {
        $course = $wpdb->get_row($wpdb->prepare("SELECT id,starts_at FROM $courses WHERE id = %d FOR UPDATE", $id));
        if ($wpdb->last_error) {
            return $failure;
        }
        if (!$course) {
            return new WP_Error('missing', 'Diese Schulung wurde nicht gefunden.');
        }
        $booked = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $attendees WHERE course_id = %d", $id));
        if ($booked === null) {
            return $failure;
        }
        if ((int) $booked !== $confirmed_count) {
            return new WP_Error('changed', 'Die Zahl der Anmeldungen hat sich geändert. Bitte prüfen und bestätigen Sie das Löschen erneut.');
        }
        if ($wpdb->delete($attendees, ['course_id' => $id], ['%d']) === false
            || $wpdb->delete($courses, ['id' => $id], ['%d']) !== 1) {
            return $failure;
        }
        $committed = $wpdb->query('COMMIT') !== false;
        return $committed ? wpts_schulungen_local($course->starts_at)->format('Y-m') : $failure;
    } finally {
        if (!$committed) {
            $wpdb->query('ROLLBACK');
        }
    }
}

function wpts_schulungen_handle_delete() {
    wpts_schulungen_admin_guard();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        wp_die('Bitte verwenden Sie die Löschbestätigung im Schulungskalender.', '', ['response' => 405]);
    }
    $input = wp_unslash($_POST);
    $id = absint(wpts_schulungen_text($input, 'id'));
    $count = wpts_schulungen_text($input, 'count');
    if (!$id || !ctype_digit($count)) {
        wp_die('Die Löschbestätigung ist ungültig.', '', ['response' => 400]);
    }
    check_admin_referer('wpts_schulungen_delete_' . $id . '_' . $count);
    $result = wpts_schulungen_delete_course($id, (int) $count);
    if (is_wp_error($result)) {
        if ($result->get_error_code() === 'changed') {
            wp_safe_redirect(wpts_schulungen_admin_url(['delete' => $id, 'changed' => 1]));
            exit;
        }
        wp_die(esc_html($result->get_error_message()), '', ['back_link' => true, 'response' => 409]);
    }
    wp_safe_redirect(wpts_schulungen_admin_url(['month' => $result, 'deleted' => 1]));
    exit;
}
add_action('admin_post_wpts_schulungen_delete', 'wpts_schulungen_handle_delete');

function wpts_schulungen_remove_attendee($course_id, $attendee_id) {
    global $wpdb;
    [$courses, $attendees] = wpts_schulungen_tables();
    if ($wpdb->query('START TRANSACTION') === false) {
        return false;
    }
    $committed = false;
    try {
        $course = $wpdb->get_var($wpdb->prepare("SELECT id FROM $courses WHERE id = %d FOR UPDATE", $course_id));
        if (!$course || $wpdb->delete($attendees, ['id' => $attendee_id, 'course_id' => $course_id], ['%d', '%d']) !== 1) {
            return false;
        }
        $committed = $wpdb->query('COMMIT') !== false;
        return $committed;
    } finally {
        if (!$committed) {
            $wpdb->query('ROLLBACK');
        }
    }
}

function wpts_schulungen_handle_remove_attendee() {
    wpts_schulungen_admin_guard();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        wp_die('Bitte verwenden Sie die Teilnehmerliste.', '', ['response' => 405]);
    }
    $input = wp_unslash($_POST);
    $course_id = absint(wpts_schulungen_text($input, 'course_id'));
    $attendee_id = absint(wpts_schulungen_text($input, 'attendee_id'));
    if (!$course_id || !$attendee_id) {
        wp_die('Die Anmeldung wurde nicht gefunden.', '', ['response' => 404]);
    }
    check_admin_referer('wpts_schulungen_remove_' . $course_id . '_' . $attendee_id);
    $removed = wpts_schulungen_remove_attendee($course_id, $attendee_id);
    wp_safe_redirect(wpts_schulungen_admin_url(['edit' => $course_id, 'attendee_removed' => $removed ? 'yes' : 'no']));
    exit;
}
add_action('admin_post_wpts_schulungen_remove_attendee', 'wpts_schulungen_handle_remove_attendee');

function wpts_schulungen_delete_page($id, $changed) {
    global $wpdb;
    [$courses, $attendees] = wpts_schulungen_tables();
    $course = $wpdb->get_row($wpdb->prepare(
        "SELECT c.title,c.starts_at,c.ends_at,(SELECT COUNT(*) FROM $attendees a WHERE a.course_id = c.id) AS booked
         FROM $courses c WHERE c.id = %d",
        $id
    ));
    if (!$course) {
        echo '<p>Diese Schulung wurde nicht gefunden.</p>';
        return;
    }
    ?>
    <h2>Schulung endgültig löschen?</h2>
    <?php if ($changed) : ?>
        <div class="notice notice-warning"><p>Die Zahl der Anmeldungen hat sich geändert. Bitte prüfen Sie die Angaben erneut.</p></div>
    <?php endif; ?>
    <p><strong><?php echo esc_html($course->title); ?></strong> · <?php echo esc_html(wpts_schulungen_when($course)); ?></p>
    <?php if ($course->booked) : ?>
        <p><?php echo esc_html((int) $course->booked === 1
            ? 'Beim Löschen wird auch die vorhandene Anmeldung entfernt.'
            : sprintf('Beim Löschen werden auch die %d vorhandenen Anmeldungen entfernt.', $course->booked)); ?> Bereits verschickte Kalender-Downloadlinks werden ungültig.</p>
        <p>Es wird keine Absagemail verschickt. Bitte benachrichtigen Sie die Teilnehmenden vor dem Löschen, wenn der Termin ausfällt.</p>
    <?php else : ?>
        <p>Für diesen Termin gibt es keine Anmeldungen. Die Schulung wird aus dem Kalender und der öffentlichen Liste entfernt.</p>
    <?php endif; ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('wpts_schulungen_delete_' . $id . '_' . $course->booked); ?>
        <input type="hidden" name="action" value="wpts_schulungen_delete">
        <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
        <input type="hidden" name="count" value="<?php echo esc_attr($course->booked); ?>">
        <p>
            <button type="submit" class="button button-link-delete">Endgültig löschen</button>
            <a class="button" href="<?php echo esc_url(wpts_schulungen_admin_url(['edit' => $id])); ?>">Abbrechen</a>
        </p>
    </form>
    <?php
}

function wpts_schulungen_admin_page() {
    wpts_schulungen_admin_guard();
    $input = wp_unslash($_GET);
    ?>
    <div class="wrap wpts-admin">
        <h1>Schulungen</h1>
        <p>
            <a href="<?php echo esc_url(wpts_schulungen_admin_url()); ?>">Monatskalender</a>
            <?php if (current_user_can('manage_options')) : ?>
                · <a href="<?php echo esc_url(wpts_schulungen_admin_url(['settings' => 1])); ?>">Einstellungen</a>
                · <a href="<?php echo esc_url(wpts_schulungen_admin_url(['newsletter' => 1])); ?>">Schulungsverteiler</a>
            <?php endif; ?>
        </p>
        <?php if (!empty($input['saved'])) : ?>
            <div class="notice notice-success"><p>Gespeichert.</p></div>
        <?php endif; ?>
        <?php if (!empty($input['deleted'])) : ?>
            <div class="notice notice-success"><p>Schulung gelöscht.</p></div>
        <?php endif; ?>
        <?php if (($input['attendee_removed'] ?? '') === 'yes') : ?>
            <div class="notice notice-success"><p>Anmeldung entfernt. Der Platz ist wieder frei.</p></div>
        <?php elseif (($input['attendee_removed'] ?? '') === 'no') : ?>
            <div class="notice notice-error"><p>Die Anmeldung konnte nicht entfernt werden oder war bereits gelöscht.</p></div>
        <?php endif; ?>
        <?php
        if (isset($input['settings']) && current_user_can('manage_options')) {
            wpts_schulungen_settings_page();
        } elseif (isset($input['newsletter']) && current_user_can('manage_options')) {
            wpts_newsletter_admin();
        } elseif (isset($input['delete'])) {
            wpts_schulungen_delete_page(absint(wpts_schulungen_text($input, 'delete')), !empty($input['changed']));
        } elseif (isset($input['edit'])) {
            wpts_schulungen_editor(absint(wpts_schulungen_text($input, 'edit')), wpts_schulungen_text($input, 'day'));
        } else {
            wpts_schulungen_month(wpts_schulungen_text($input, 'month'));
        }
        ?>
    </div>
    <?php
}

function wpts_schulungen_settings_page() {
    $keys = wpts_schulungen_turnstile();
    ?>
    <h2>Online-Anmeldung</h2>
    <p>Richten Sie ein Cloudflare-Turnstile-Widget für <strong><?php echo esc_html(wp_parse_url(home_url(), PHP_URL_HOST)); ?></strong> ein. Ohne Schlüssel ist die Buchung geschlossen.</p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('wpts_schulungen_settings'); ?>
        <input type="hidden" name="action" value="wpts_schulungen_settings">
        <p><label>Turnstile-Sitekey<br><input name="site" class="regular-text" value="<?php echo esc_attr($keys['site']); ?>"></label></p>
        <p><label>Turnstile-Secret<br><input name="secret" class="regular-text" type="password" autocomplete="new-password" placeholder="<?php echo $keys['secret'] ? 'Bereits hinterlegt' : ''; ?>"></label></p>
        <p><label><input type="checkbox" name="clear_keys" value="1"> Schlüssel entfernen und Buchung schließen</label></p>
        <?php submit_button(); ?>
    </form>
    <?php wpts_schulungen_mail_settings_form(); ?>
    <h2>Im Beitrag einfügen</h2>
    <p>Im Block-Editor den Block „Schulungstermine“ einsetzen oder den Shortcode <code>[schulungen_termine]</code> verwenden.</p>
    <h2>Berechtigungen</h2>
    <p>Administratoren können die Berechtigung „Schulungen verwalten“ im Profil eines anderen WordPress-Benutzers vergeben.</p>
    <?php
}

function wpts_schulungen_month($requested) {
    global $wpdb;
    [$courses, $attendees] = wpts_schulungen_tables();
    $month = DateTimeImmutable::createFromFormat('!Y-m', $requested, wpts_schulungen_timezone());
    if (!$month || $month->format('Y-m') !== $requested) {
        $month = (new DateTimeImmutable('now', wpts_schulungen_timezone()))->modify('first day of this month')->setTime(0, 0);
    }
    $next = $month->modify('+1 month');
    $utc = new DateTimeZone('UTC');
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT c.id,c.title,c.starts_at,c.capacity,c.published,c.delivery,
                (SELECT COUNT(*) FROM $attendees a WHERE a.course_id = c.id) AS booked
         FROM $courses c WHERE c.starts_at >= %s AND c.starts_at < %s ORDER BY c.starts_at,c.id",
        $month->setTimezone($utc)->format('Y-m-d H:i:s'),
        $next->setTimezone($utc)->format('Y-m-d H:i:s')
    ));
    $grouped = [];
    foreach ($rows as $course) {
        $grouped[wpts_schulungen_local($course->starts_at)->format('Y-m-d')][] = $course;
    }
    $first = $month->modify('-' . ((int) $month->format('N') - 1) . ' days');
    $cells = (int) ceil(((int) $month->format('N') - 1 + (int) $month->format('t')) / 7) * 7;
    ?>
    <div class="wpts-admin-toolbar">
        <h2><?php echo esc_html(wp_date('F Y', $month->getTimestamp(), wpts_schulungen_timezone())); ?></h2>
        <div>
            <a class="button" aria-label="Vorheriger Monat" href="<?php echo esc_url(wpts_schulungen_admin_url(['month' => $month->modify('-1 month')->format('Y-m')])); ?>">‹</a>
            <a class="button" href="<?php echo esc_url(wpts_schulungen_admin_url()); ?>">Aktueller Monat</a>
            <a class="button" aria-label="Nächster Monat" href="<?php echo esc_url(wpts_schulungen_admin_url(['month' => $next->format('Y-m')])); ?>">›</a>
            <a class="button button-primary" href="<?php echo esc_url(wpts_schulungen_admin_url(['edit' => 0])); ?>">Neue Schulung</a>
        </div>
    </div>
    <div class="wpts-admin-scroll" tabindex="0" aria-label="Schulungskalender">
        <table class="widefat wpts-calendar">
            <thead><tr><?php foreach (['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'] as $name) : ?><th scope="col"><?php echo esc_html($name); ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php for ($index = 0; $index < $cells; $index++) :
                $day = $first->modify("+$index days");
                $key = $day->format('Y-m-d');
                if ($index % 7 === 0) : ?><tr><?php endif; ?>
                <td class="<?php echo $day->format('m') !== $month->format('m') ? 'wpts-outside' : ''; ?>">
                    <a class="wpts-day" aria-label="<?php echo esc_attr('Schulung anlegen: ' . $day->format('d.m.Y')); ?>" href="<?php echo esc_url(wpts_schulungen_admin_url(['edit' => 0, 'day' => $key])); ?>"><?php echo esc_html($day->format('j')); ?> <span aria-hidden="true">+</span></a>
                    <?php foreach ($grouped[$key] ?? [] as $course) : ?>
                        <a class="wpts-event" href="<?php echo esc_url(wpts_schulungen_admin_url(['edit' => $course->id])); ?>">
                            <small><?php echo esc_html(wpts_schulungen_local($course->starts_at)->format('H:i') . ' · ' . $course->booked . '/' . $course->capacity . (wpts_schulungen_is_onsite($course) ? ' · Vor Ort' : '') . ($course->published ? '' : ' · Entwurf')); ?></small>
                            <?php echo esc_html($course->title); ?>
                        </a>
                    <?php endforeach; ?>
                </td>
                <?php if ($index % 7 === 6) : ?></tr><?php endif;
            endfor; ?>
            </tbody>
        </table>
    </div>
    <?php
}

function wpts_schulungen_editor($id, $day) {
    global $wpdb;
    [$courses, $attendees] = wpts_schulungen_tables();
    $course = $id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM $courses WHERE id = %d", $id)) : null;
    if ($id && !$course) {
        echo '<p>Diese Schulung wurde nicht gefunden.</p>';
        return;
    }
    $start = $course ? wpts_schulungen_local($course->starts_at) : null;
    $end = $course ? wpts_schulungen_local($course->ends_at) : null;
    $selected_day = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) ? $day : (new DateTimeImmutable('now', wpts_schulungen_timezone()))->format('Y-m-d');
    $onsite = $course && wpts_schulungen_is_onsite($course);
    $bookings = $course ? $wpdb->get_results($wpdb->prepare(
        "SELECT id,name,email,company,address,booked_at,mail_sent FROM $attendees WHERE course_id = %d ORDER BY id",
        $id
    )) : [];
    if ($start) {
        echo '<p><a href="' . esc_url(wpts_schulungen_admin_url(['month' => $start->format('Y-m')])) . '">← Zum Terminmonat</a></p>';
    }
    ?>
    <h2><?php echo $course ? 'Schulung bearbeiten' : 'Neue Schulung'; ?></h2>
    <form class="wpts-editor" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('wpts_schulungen_course'); ?>
        <input type="hidden" name="action" value="wpts_schulungen_course">
        <input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
        <p><label>Titel<br><input class="regular-text" name="title" maxlength="200" value="<?php echo esc_attr($course->title ?? ''); ?>" required></label></p>
        <p><label>Kurzbeschreibung<br><textarea class="large-text" name="description" rows="4" maxlength="2000" required><?php echo esc_textarea($course->description ?? ''); ?></textarea></label></p>
        <div class="wpts-admin-fields">
            <label>Datum<br><input name="day" type="date" value="<?php echo esc_attr($start ? $start->format('Y-m-d') : $selected_day); ?>" required></label>
            <label>Beginn<br><input name="start" type="time" value="<?php echo esc_attr($start ? $start->format('H:i') : '09:00'); ?>" required></label>
            <label>Ende<br><input name="end" type="time" value="<?php echo esc_attr($end ? $end->format('H:i') : '11:00'); ?>" required></label>
            <label>Maximale Teilnehmerzahl<br><input name="capacity" type="number" min="<?php echo esc_attr(max(1, count($bookings))); ?>" max="500" value="<?php echo esc_attr($course->capacity ?? 12); ?>" required></label>
        </div>
        <p><label>Durchführung<br><select id="wpts-delivery" name="delivery">
            <option value="online" <?php selected(!$onsite); ?>>Online</option>
            <option value="onsite" <?php selected($onsite); ?>>Vor Ort</option>
        </select></label></p>
        <div id="wpts-online-fields">
            <p><label>Plattform<br><input name="platform" class="regular-text" maxlength="100" value="<?php echo esc_attr(($course->platform ?? '') ?: 'Microsoft Teams'); ?>"></label></p>
            <p><label>Einwahllink<br><input name="meeting_url" class="regular-text" type="url" pattern="https://.+" value="<?php echo esc_attr($course->meeting_url ?? ''); ?>"></label></p>
        </div>
        <div id="wpts-onsite-fields">
            <p><label>Name des Veranstaltungsorts<br><input name="venue_name" class="regular-text" maxlength="200" value="<?php echo esc_attr($course->venue_name ?? ''); ?>"></label></p>
            <p><label>Anschrift des Veranstaltungsorts<br><textarea name="venue_address" class="large-text" rows="3" maxlength="500"><?php echo esc_textarea($course->venue_address ?? ''); ?></textarea></label></p>
        </div>
        <p><label>Schulungsbild (Mediathek-ID)<br><input name="image_id" id="wpts-image-id" type="number" min="0" value="<?php echo esc_attr($course->image_id ?? 0); ?>"></label>
        <?php if (current_user_can('upload_files')) : ?><button class="button" type="button" id="wpts-select-image">Bild auswählen</button><?php endif; ?></p>
        <div id="wpts-image-preview"><?php echo wp_get_attachment_image($course->image_id ?? 0, 'thumbnail'); ?></div>
        <p><label><input type="checkbox" name="published" value="1" <?php checked((int) ($course->published ?? 0), 1); ?>> In der Schulungsliste veröffentlichen</label></p>
        <?php if ($bookings) : ?>
            <p class="description">Bereits verschickte Bestätigungsmails werden bei Terminänderungen nicht erneut versendet.</p>
        <?php endif;
        submit_button('Schulung speichern'); ?>
    </form>
    <?php if ($course) : ?>
        <p><a class="button-link-delete" href="<?php echo esc_url(wpts_schulungen_admin_url(['delete' => $id])); ?>">Schulung löschen</a></p>
        <h2>Teilnehmende (<?php echo esc_html(count($bookings) . ' von ' . $course->capacity); ?>)</h2>
        <?php if (!$bookings) : ?>
            <p>Für diesen Termin gibt es noch keine Anmeldungen.</p>
        <?php else : ?>
            <div class="wpts-admin-scroll"><table class="widefat striped">
                <thead><tr><th>Name</th><th>E-Mail</th><th>Firma</th><th>Anschrift</th><th>Bestätigung</th><th>Aktion</th></tr></thead>
                <tbody>
                <?php foreach ($bookings as $booking) : ?>
                    <tr>
                        <td><?php echo esc_html($booking->name); ?></td>
                        <td><?php echo esc_html($booking->email); ?></td>
                        <td><?php echo esc_html($booking->company); ?></td>
                        <td><?php echo nl2br(esc_html($booking->address)); ?></td>
                        <td><?php echo $booking->mail_sent ? 'An Maildienst übergeben' : 'Versand nicht bestätigt'; ?></td>
                        <td>
                            <details>
                                <summary>Anmeldung entfernen</summary>
                                <p>Der Platz wird freigegeben. Es wird keine Absagemail verschickt.</p>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <?php wp_nonce_field('wpts_schulungen_remove_' . $id . '_' . $booking->id); ?>
                                    <input type="hidden" name="action" value="wpts_schulungen_remove_attendee">
                                    <input type="hidden" name="course_id" value="<?php echo esc_attr($id); ?>">
                                    <input type="hidden" name="attendee_id" value="<?php echo esc_attr($booking->id); ?>">
                                    <button class="button button-link-delete" type="submit">Endgültig entfernen</button>
                                </form>
                            </details>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif;
    endif;
}
