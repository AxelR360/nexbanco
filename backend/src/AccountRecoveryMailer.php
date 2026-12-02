<?php

use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

class AccountRecoveryMailer {
    public static function isConfigured(): bool {
        $host = trim((string)(getenv('MAIL_HOST') ?: ''));
        $fromAddress = trim((string)(getenv('MAIL_FROM_ADDRESS') ?: ''));
        $username = trim((string)(getenv('MAIL_USERNAME') ?: ''));
        $password = (string)(getenv('MAIL_PASSWORD') ?: '');

        return $host !== ''
            && filter_var($fromAddress, FILTER_VALIDATE_EMAIL) !== false
            && (($username === '') === ($password === ''));
    }

    public static function send(string $address, string $subject, string $body): void {
        if (!self::isConfigured()) {
            throw new RuntimeException('El envío de correo no está configurado.');
        }

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = getenv('MAIL_HOST');
        $mail->Port = (int)(getenv('MAIL_PORT') ?: 587);
        $mail->Timeout = 10;
        $mail->SMTPAuth = (getenv('MAIL_USERNAME') ?: '') !== '';

        if ($mail->SMTPAuth) {
            $mail->Username = getenv('MAIL_USERNAME');
            $mail->Password = getenv('MAIL_PASSWORD') ?: '';
        }

        $encryption = strtolower(getenv('MAIL_ENCRYPTION') ?: 'tls');
        if ($encryption === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } elseif ($encryption === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($encryption !== 'none') {
            throw new RuntimeException('MAIL_ENCRYPTION debe ser tls, ssl o none.');
        }

        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->setFrom(
            getenv('MAIL_FROM_ADDRESS'),
            getenv('MAIL_FROM_NAME') ?: 'NexoBank'
        );
        $mail->addAddress($address);
        $mail->Subject = $subject;
        $mail->Body = $body;

        try {
            if (!$mail->send()) {
                throw new RuntimeException('No se pudo enviar el correo de recuperación.');
            }
        } catch (MailException $error) {
            throw new RuntimeException('No se pudo enviar el correo de recuperación.', 0, $error);
        }
    }
}
