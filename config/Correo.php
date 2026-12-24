<?php
/**
 * Enviar un correo desde el CRUD (2026-12-21).
 *
 * Por SMTP con PHPMailer (lib/phpmailer), sin depender de sendmail. Los datos
 * salen de config/mail.local.php, que NO va al repo (ver mail.local.php.example):
 * MAIL_HOST, MAIL_PORT, MAIL_USER, MAIL_PASS, MAIL_FROM, MAIL_FROM_NAME y APP_URL.
 * Con MAIL_HOST vacío el correo queda apagado y configurado() lo dice.
 *
 * Solo texto plano: un correo con HTML y botones es justamente lo que parece phishing.
 */
require_once __DIR__ . '/../lib/phpmailer/Exception.php';
require_once __DIR__ . '/../lib/phpmailer/PHPMailer.php';
require_once __DIR__ . '/../lib/phpmailer/SMTP.php';
if (file_exists(__DIR__ . '/mail.local.php')) {
    require_once __DIR__ . '/mail.local.php';
}

use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

final class Correo {
    /** Motivo del último envío fallido, tal como lo informó el servidor de correo. */
    public static $detalle = '';

    public static function configurado() {
        return defined('MAIL_HOST') && trim((string)MAIL_HOST) !== ''
            && defined('MAIL_FROM') && trim((string)MAIL_FROM) !== '';
    }

    /** Dirección pública del CRUD, para armar enlaces (termina en /). */
    public static function urlApp() {
        $url = defined('APP_URL') ? (string)APP_URL : '';
        return rtrim($url, '/') . '/';
    }

    /** Devuelve '' si se envió, o el motivo si no. */
    public static function enviar($para, $asunto, $texto, $remitente = null) {
        self::$detalle = '';
        if (!self::configurado()) {
            return 'correo no configurado';
        }
        if (!filter_var($para, FILTER_VALIDATE_EMAIL)) {
            return 'dirección inválida';
        }

        $m = new PHPMailer(true);
        try {
            $m->isSMTP();
            $m->Host = (string)MAIL_HOST;
            $m->Port = (int)(defined('MAIL_PORT') ? MAIL_PORT : 587);
            $m->SMTPAuth = trim((string)(defined('MAIL_USER') ? MAIL_USER : '')) !== '';
            if ($m->SMTPAuth) {
                $m->Username = (string)MAIL_USER;
                $m->Password = (string)MAIL_PASS;
            }
            $m->SMTPSecure = $m->Port === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
            $m->CharSet = PHPMailer::CHARSET_UTF8;
            $m->Timeout = 15;

            $m->setFrom((string)MAIL_FROM, (string)($remitente ?? (defined('MAIL_FROM_NAME') ? MAIL_FROM_NAME : 'CRUD')));
            $m->addAddress($para);
            $m->Subject = $asunto;
            $m->isHTML(false);
            $m->Body = $texto;
            $m->send();
            return '';
        } catch (MailException $e) {
            self::$detalle = $e->getMessage();
            error_log('CRUD correo: ' . $e->getMessage());
            return 'no se pudo enviar';
        }
    }
}
