<?php

defined('ABSPATH') || exit;

function wpts_schulungen_mail_settings() {
    return wp_parse_args(get_option('wpts_schulungen_mail', []), [
        'enabled' => false,
        'from' => '',
        'name' => 'WP Schulungen',
        'host' => '',
        'port' => 587,
        'encryption' => 'tls',
        'username' => '',
        'password' => '',
    ]);
}

function wpts_schulungen_mail($recipient, $subject, $body) {
    $settings = wpts_schulungen_mail_settings();
    if (!$settings['enabled']) {
        $headers = [];
        if ($settings['from']) {
            $name = str_replace(['<', '>'], '', $settings['name']);
            $headers[] = 'From: ' . ($name ? $name . ' <' . $settings['from'] . '>' : $settings['from']);
        }
        return wp_mail($recipient, $subject, $body, $headers);
    }

    // Keep this transport independent of mail sent by WordPress and other plugins.
    require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
    require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
    require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
    $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mailer->isSMTP();
        $mailer->Host = $settings['host'];
        $mailer->Port = (int) $settings['port'];
        $mailer->SMTPSecure = $settings['encryption'];
        $mailer->SMTPAuth = true;
        $mailer->Username = $settings['username'];
        $mailer->Password = $settings['password'];
        $mailer->Timeout = 12;
        $mailer->CharSet = 'UTF-8';
        $mailer->setFrom($settings['from'], $settings['name']);
        $mailer->addAddress($recipient);
        $mailer->Subject = $subject;
        $mailer->Body = $body;
        return $mailer->send();
    } catch (\PHPMailer\PHPMailer\Exception $error) {
        return false;
    }
}

function wpts_schulungen_require_mail_admin($action) {
    if (!current_user_can('manage_options')) {
        wp_die('Nur Administratoren können die E-Mail-Einstellungen verwalten.', '', ['response' => 403]);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        wp_die('Bitte verwenden Sie das Formular in den Schulungseinstellungen.', '', ['response' => 405]);
    }
    check_admin_referer($action);
}

function wpts_schulungen_save_mail_settings() {
    wpts_schulungen_require_mail_admin('wpts_schulungen_mail_settings');
    $input = wp_unslash($_POST);
    $existing = wpts_schulungen_mail_settings();
    $new_password = is_string($input['password'] ?? null) ? $input['password'] : '';
    $settings = [
        'enabled' => isset($input['enabled']),
        'from' => wpts_schulungen_text($input, 'from'),
        'name' => wpts_schulungen_text($input, 'name'),
        'host' => wpts_schulungen_text($input, 'host'),
        'port' => absint(wpts_schulungen_text($input, 'port')),
        'encryption' => wpts_schulungen_text($input, 'encryption'),
        'username' => wpts_schulungen_text($input, 'username'),
        'password' => isset($input['clear_password']) ? '' : ($new_password !== '' ? $new_password : $existing['password']),
    ];
    if (($settings['from'] !== '' && !is_email($settings['from']))
        || !in_array($settings['encryption'], ['tls', 'ssl'], true)
        || $settings['port'] < 1 || $settings['port'] > 65535
        || strlen($settings['password']) > 1024 || preg_match('/[\r\n\x00]/', $settings['password'])) {
        wp_die('Bitte prüfen Sie Absenderadresse, SMTP-Port, Verschlüsselung und Passwort.', '', ['back_link' => true, 'response' => 400]);
    }
    if ($settings['enabled'] && (!$settings['from'] || !$settings['username'] || $settings['password'] === ''
        || !filter_var($settings['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
        wp_die('Für SMTP werden ein gültiger Servername, Absender, Benutzername und Passwort benötigt.', '', ['back_link' => true, 'response' => 400]);
    }
    update_option('wpts_schulungen_mail', $settings, false);
    wp_safe_redirect(wpts_schulungen_admin_url(['settings' => 1, 'saved' => 1]));
    exit;
}
add_action('admin_post_wpts_schulungen_mail_settings', 'wpts_schulungen_save_mail_settings');

function wpts_schulungen_send_test_mail() {
    wpts_schulungen_require_mail_admin('wpts_schulungen_test_mail');
    $recipient = wpts_schulungen_text(wp_unslash($_POST), 'recipient');
    if (!is_email($recipient)) {
        wp_die('Bitte geben Sie eine gültige Empfängeradresse ein.', '', ['back_link' => true, 'response' => 400]);
    }
    $sent = wpts_schulungen_mail($recipient, 'WP Schulungen – Testmail für Schulungsbestätigungen', 'Das ist eine Testmail aus der Schulungsverwaltung.');
    wp_safe_redirect(wpts_schulungen_admin_url(['settings' => 1, 'mail_test' => $sent ? 'sent' : 'failed']));
    exit;
}
add_action('admin_post_wpts_schulungen_test_mail', 'wpts_schulungen_send_test_mail');

function wpts_schulungen_mail_settings_form() {
    $settings = wpts_schulungen_mail_settings();
    $test = wpts_schulungen_text(wp_unslash($_GET), 'mail_test');
    ?>
    <h2>Versand von Bestätigungsmails</h2>
    <p>Der Absender und der SMTP-Versand gelten für Schulungsmails. Ist SMTP deaktiviert, wird der WordPress-Mailversand verwendet.</p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('wpts_schulungen_mail_settings'); ?>
        <input type="hidden" name="action" value="wpts_schulungen_mail_settings">
        <p><label>Absender-E-Mail<br><input name="from" type="email" class="regular-text" value="<?php echo esc_attr($settings['from']); ?>"></label></p>
        <p><label>Absendername<br><input name="name" class="regular-text" maxlength="100" value="<?php echo esc_attr($settings['name']); ?>"></label></p>
        <p><label><input name="enabled" type="checkbox" value="1" <?php checked($settings['enabled']); ?>> SMTP für Schulungsmails verwenden</label></p>
        <p><label>SMTP-Server<br><input name="host" class="regular-text" placeholder="smtp.example.de" value="<?php echo esc_attr($settings['host']); ?>"></label></p>
        <div class="wpts-admin-fields">
            <label>Port<br><input name="port" type="number" min="1" max="65535" value="<?php echo esc_attr($settings['port']); ?>" required></label>
            <label>Verschlüsselung<br><select name="encryption">
                <option value="tls" <?php selected($settings['encryption'], 'tls'); ?>>STARTTLS (meist 587)</option>
                <option value="ssl" <?php selected($settings['encryption'], 'ssl'); ?>>Implizites TLS (meist 465)</option>
            </select></label>
        </div>
        <p><label>SMTP-Benutzername<br><input name="username" class="regular-text" autocomplete="off" value="<?php echo esc_attr($settings['username']); ?>"></label></p>
        <p><label>SMTP-Passwort<br><input name="password" type="password" class="regular-text" autocomplete="new-password" placeholder="<?php echo $settings['password'] ? 'Bereits hinterlegt' : ''; ?>"></label></p>
        <?php if ($settings['password']) : ?>
            <p><label><input name="clear_password" type="checkbox" value="1"> Gespeichertes SMTP-Passwort entfernen</label></p>
        <?php endif; ?>
        <?php submit_button('Versandeinstellungen speichern'); ?>
    </form>
    <h3>Testmail senden</h3>
    <?php if ($test === 'sent') : ?>
        <div class="notice notice-success inline"><p>Die Testmail wurde an den Maildienst übergeben. Bitte prüfen Sie den Posteingang.</p></div>
    <?php elseif ($test === 'failed') : ?>
        <div class="notice notice-error inline"><p>Die Testmail konnte nicht versendet werden. Bitte prüfen Sie die gespeicherten Versandeinstellungen.</p></div>
    <?php endif; ?>
    <p>Die Testmail verwendet die gespeicherten Versandeinstellungen.</p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('wpts_schulungen_test_mail'); ?>
        <input type="hidden" name="action" value="wpts_schulungen_test_mail">
        <label>Empfänger-E-Mail <input name="recipient" type="email" class="regular-text" required></label>
        <button type="submit" class="button">Testmail senden</button>
    </form>
    <?php
}
