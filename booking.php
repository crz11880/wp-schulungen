<?php

defined('ABSPATH') || exit;

function wpts_schulungen_captcha($token) {
    $keys = wpts_schulungen_turnstile();
    if (!$keys['secret'] || !$token || strlen($token) > 2048) {
        return false;
    }
    $response = wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
        'timeout' => 8,
        'body' => ['secret' => $keys['secret'], 'response' => $token],
    ]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return false;
    }
    $result = json_decode(wp_remote_retrieve_body($response), true);
    $host = wp_parse_url(home_url(), PHP_URL_HOST);
    return !empty($result['success']) && ($result['action'] ?? '') === WPTS_SCHULUNGEN_ACTION
        && strtolower($result['hostname'] ?? '') === strtolower($host ?? '');
}

function wpts_schulungen_text($data, $key, $multiline = false) {
    $value = $data[$key] ?? '';
    if (!is_string($value)) {
        return '';
    }
    return $multiline ? sanitize_textarea_field($value) : sanitize_text_field($value);
}

function wpts_schulungen_length($value) {
    return preg_match_all('/./us', $value);
}

function wpts_schulungen_ajax_book() {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        wp_send_json_error(['message' => 'Bitte verwenden Sie das Anmeldeformular.'], 405);
    }
    $input = wp_unslash($_POST);
    $course_id = absint(wpts_schulungen_text($input, 'course_id'));
    $people = $input['people'] ?? null;
    if (!$course_id || !is_array($people) || count($people) < 1 || count($people) > 50) {
        wp_send_json_error(['message' => 'Pro Anmeldung sind 1 bis 50 Personen möglich.'], 400);
    }

    $data = [];
    foreach ($people as $person) {
        if (!is_array($person)) {
            wp_send_json_error(['message' => 'Bitte prüfen Sie die Teilnehmerdaten.'], 400);
        }
        $first_name = wpts_schulungen_text($person, 'first_name');
        $last_name = wpts_schulungen_text($person, 'last_name');
        $email = strtolower(wpts_schulungen_text($person, 'email'));
        $company = wpts_schulungen_text($person, 'company');
        $address = wpts_schulungen_text($person, 'address', true);
        if ($first_name === '' || $last_name === '' || wpts_schulungen_length($first_name) > 99
            || wpts_schulungen_length($last_name) > 99 || !is_email($email) || strlen($email) > 254
            || wpts_schulungen_length($company) > 200 || wpts_schulungen_length($address) > 500) {
            wp_send_json_error(['message' => 'Bitte geben Sie für jede Person einen Vornamen, einen Nachnamen und eine gültige E-Mail-Adresse ein und prüfen Sie die Feldlängen.'], 400);
        }
        $name = $first_name . ' ' . $last_name;
        $email_hash = hash('sha256', $email);
        if (isset($data[$email_hash])) {
            wp_send_json_error(['message' => 'Bitte verwenden Sie für jede Person eine eigene E-Mail-Adresse.'], 409);
        }
        $data[$email_hash] = compact('name', 'email', 'company', 'address', 'email_hash');
    }
    if (!wpts_schulungen_captcha(wpts_schulungen_text($input, 'cf-turnstile-response'))) {
        wp_send_json_error(['message' => 'Der Bot-Schutz konnte nicht bestätigt werden. Bitte versuchen Sie es erneut.'], 400);
    }

    // Generate all tokens before taking the course row lock.
    $tokens = [];
    foreach ($data as $hash => $person) {
        $tokens[$hash] = bin2hex(random_bytes(32));
    }
    $result = wpts_schulungen_book($course_id, $data, $tokens);
    if (is_wp_error($result)) {
        wp_send_json_error(['message' => $result->get_error_message()], 409);
    }

    global $wpdb;
    [, $attendees] = wpts_schulungen_tables();
    $sent = 0;
    foreach ($result['records'] as $hash => $id) {
        if (wpts_schulungen_send_confirmation($result['course'], $data[$hash], $tokens[$hash])) {
            $sent++;
            $wpdb->update($attendees, ['mail_sent' => 1], ['id' => $id]);
        }
    }

    $message = $sent === count($data)
        ? 'Vielen Dank! Die Anmeldung war erfolgreich. Jede Person erhält eine eigene Bestätigung per E-Mail.'
        : 'Die Anmeldung wurde gespeichert. Mindestens eine Bestätigungsmail konnte nicht versendet werden. Bitte wenden Sie sich an den Veranstalter und buchen Sie nicht erneut.';
    wp_send_json_success([
        'message' => $message,
        'booked' => $result['booked'],
        'capacity' => (int) $result['course']->capacity,
    ]);
}
add_action('wp_ajax_' . WPTS_SCHULUNGEN_ACTION, 'wpts_schulungen_ajax_book');
add_action('wp_ajax_nopriv_' . WPTS_SCHULUNGEN_ACTION, 'wpts_schulungen_ajax_book');

function wpts_schulungen_book($course_id, $data, $tokens) {
    global $wpdb;
    [$courses, $attendees] = wpts_schulungen_tables();
    $failed = new WP_Error('database', 'Die Anmeldung konnte nicht gespeichert werden. Bitte versuchen Sie es später erneut.');
    if ($wpdb->query('START TRANSACTION') === false) {
        return $failed;
    }
    $committed = false;
    try {
        $course = $wpdb->get_row($wpdb->prepare("SELECT * FROM $courses WHERE id = %d FOR UPDATE", $course_id));
        if ($wpdb->last_error) {
            return $failed;
        }
        if (!$course || !$course->published || $course->starts_at <= gmdate('Y-m-d H:i:s')) {
            return new WP_Error('closed', 'Für diesen Termin ist die Anmeldung geschlossen.');
        }
        $registered = $wpdb->get_col($wpdb->prepare("SELECT email_hash FROM $attendees WHERE course_id = %d", $course_id));
        if ($wpdb->last_error) {
            return $failed;
        }
        if (array_intersect_key($data, array_fill_keys($registered, true))) {
            return new WP_Error('already_booked', 'Mindestens eine E-Mail-Adresse ist für diesen Termin bereits angemeldet. Es wurde kein weiterer Platz gebucht.');
        }
        $booked = count($registered) + count($data);
        if ($booked > $course->capacity) {
            return new WP_Error('capacity', 'Für diese Gruppe sind nicht mehr genügend Plätze frei. Es wurde kein Platz gebucht.');
        }
        $records = [];
        $now = gmdate('Y-m-d H:i:s');
        foreach ($data as $hash => $person) {
            $insert = $wpdb->insert($attendees, $person + [
                'course_id' => $course_id,
                'calendar_hash' => hash('sha256', $tokens[$hash]),
                'booked_at' => $now,
            ]);
            if ($insert === false) {
                return $failed;
            }
            $records[$hash] = $wpdb->insert_id;
        }
        $committed = $wpdb->query('COMMIT') !== false;
        return $committed ? compact('course', 'records', 'booked') : $failed;
    } finally {
        if (!$committed) {
            $wpdb->query('ROLLBACK');
        }
    }
}

function wpts_schulungen_send_confirmation($course, $person, $token) {
    $download = add_query_arg([
        'action' => 'wpts_schulung_kalender',
        'ticket' => $token,
    ], admin_url('admin-post.php'));
    $meeting = wpts_schulungen_is_onsite($course)
        ? "Veranstaltungsort:\n" . $course->venue_name . "\n" . $course->venue_address
        : 'Einwahllink (' . $course->platform . '): ' . $course->meeting_url;
    $body = implode("\n", [
        'Guten Tag ' . $person['name'] . ',',
        '',
        'Ihre Anmeldung zur folgenden Schulung ist bestätigt:',
        $course->title,
        wpts_schulungen_when($course),
        '',
        $meeting,
        'Zum Kalender hinzufügen (.ics): ' . $download,
        '',
        wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES) ?: 'Ihr Schulungsteam',
    ]);
    return wpts_schulungen_mail($person['email'], 'Ihre Schulungsanmeldung: ' . $course->title, $body);
}

function wpts_schulungen_ics_text($value) {
    return str_replace(["\\", "\r\n", "\r", "\n", ',', ';'], ['\\\\', '\n', '\n', '\n', '\,', '\;'], $value);
}

function wpts_schulungen_ics_fold($line) {
    $folded = '';
    while (strlen($line) > 75) {
        $length = 75;
        while ((ord($line[$length]) & 0xC0) === 0x80) {
            $length--;
        }
        $folded .= substr($line, 0, $length) . "\r\n";
        $line = ' ' . substr($line, $length);
    }
    return $folded . $line;
}

function wpts_schulungen_download() {
    $token = wpts_schulungen_text(wp_unslash($_GET), 'ticket');
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        wp_die('Der Kalenderlink ist ungültig.', '', ['response' => 404]);
    }

    global $wpdb;
    [$courses, $attendees] = wpts_schulungen_tables();
    $course = $wpdb->get_row($wpdb->prepare(
        "SELECT c.* FROM $attendees a INNER JOIN $courses c ON c.id = a.course_id WHERE a.calendar_hash = %s",
        hash('sha256', $token)
    ));
    if (!$course) {
        wp_die('Der Kalenderlink ist ungültig.', '', ['response' => 404]);
    }
    $host = wp_parse_url(home_url(), PHP_URL_HOST);
    $lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//WP Schulungen//Termine//DE',
        'BEGIN:VEVENT',
        'UID:wpts-schulung-' . $course->id . '@' . $host,
        'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'DTSTART:' . wpts_schulungen_utc($course->starts_at)->format('Ymd\THis\Z'),
        'DTEND:' . wpts_schulungen_utc($course->ends_at)->format('Ymd\THis\Z'),
        'SUMMARY:' . wpts_schulungen_ics_text($course->title),
    ];
    if (wpts_schulungen_is_onsite($course)) {
        $location = $course->venue_name . ', ' . preg_replace('/\R/u', ', ', $course->venue_address);
        $lines[] = 'LOCATION:' . wpts_schulungen_ics_text($location);
        $lines[] = 'DESCRIPTION:' . wpts_schulungen_ics_text($course->description);
    } else {
        $lines[] = 'DESCRIPTION:' . wpts_schulungen_ics_text($course->description . "\nEinwahllink: " . $course->meeting_url);
        $lines[] = 'URL:' . $course->meeting_url;
    }
    $lines[] = 'END:VEVENT';
    $lines[] = 'END:VCALENDAR';
    nocache_headers();
    header('Content-Type: text/calendar; charset=UTF-8');
    header('Content-Disposition: attachment; filename="schulung.ics"');
    header('X-Content-Type-Options: nosniff');
    echo implode("\r\n", array_map('wpts_schulungen_ics_fold', $lines)) . "\r\n";
    exit;
}
add_action('admin_post_wpts_schulung_kalender', 'wpts_schulungen_download');
add_action('admin_post_nopriv_wpts_schulung_kalender', 'wpts_schulungen_download');
