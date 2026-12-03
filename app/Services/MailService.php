<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use Throwable;

class MailService
{
    /**
     * Dispatch an email.
     * When MAIL_ENABLED=false, gracefully logs the email to storage/logs/mail.log
     * without making network calls, returning a mocked success response.
     */
    public static function sendRaw(
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlBody,
        ?string $textBody = null,
        bool $redactBodyInLog = false
    ): array {
        $toEmail = trim($toEmail);
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'success' => false,
                'error' => 'Invalid recipient email address'
            ];
        }

        $smtpCfg = SystemSettingsService::resolveProviderConfig('smtp');
        $mailEnabled = !empty($smtpCfg['mail_enabled']);
        $fromEmail = (string) ($smtpCfg['from_address'] ?: 'no-reply@monkitx.com');
        $fromName = (string) ($smtpCfg['from_name'] ?: 'Monk IT X');

        if (!$mailEnabled) {
            self::logMail(
                '[MOCK DISPATCH] (MAIL_ENABLED=false)',
                $toEmail,
                $subject,
                $redactBodyInLog ? '[Sensitive OTP content redacted from logs]' : $htmlBody
            );

            return [
                'success' => true,
                'mocked' => true,
                'message' => 'Email logged safely in mock mode (MAIL_ENABLED=false)',
                'recipient' => $toEmail,
                'subject' => $subject
            ];
        }

        // Live SMTP delivery
        try {
            $host = (string) ($smtpCfg['host'] ?? '');
            $port = (int) ($smtpCfg['port'] ?? 587);
            $username = (string) ($smtpCfg['username'] ?? '');
            $password = (string) ($smtpCfg['password'] ?? '');
            $encryption = strtolower((string) ($smtpCfg['encryption'] ?? 'tls'));
            $timeout = max(5, min(60, (int) ($smtpCfg['timeout'] ?? Config::getInt('MAIL_TIMEOUT', 15))));

            if (empty($host)) {
                throw new \RuntimeException('MAIL_HOST is not configured');
            }

            self::sendSmtpSocket(
                $host,
                $port,
                $username,
                $password,
                $encryption,
                $fromEmail,
                $fromName,
                $toEmail,
                $toName,
                $subject,
                $htmlBody,
                $textBody,
                $timeout
            );

            self::logMail(
                '[LIVE SMTP DISPATCH]',
                $toEmail,
                $subject,
                'Successfully delivered via SMTP'
            );

            return [
                'success' => true,
                'mocked' => false,
                'message' => 'Email sent successfully via SMTP'
            ];
        } catch (Throwable $e) {
            self::logMailError($toEmail, $subject, $e->getMessage());

            return [
                'success' => false,
                'mocked' => false,
                'error' => 'SMTP Delivery Error: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Send Signup OTP Verification Email (never includes OTP in subject or logs)
     */
    public static function sendSignupOtp(
        string $toEmail,
        string $toName,
        string $otpCode,
        int $expiryMinutes = 15
    ): array {
        $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
        $safeOtp = htmlspecialchars($otpCode, ENT_QUOTES, 'UTF-8');
        $subject = 'Your Monk IT X Email Verification Code';
        $content = <<<HTML
            <h2 style="margin: 0 0 12px; color: #111827; font-size: 22px; font-weight: 700;">Verify Your Email Address</h2>
            <p style="margin: 0 0 20px; color: #4b5563; font-size: 15px; line-height: 1.5;">
                Hi <strong>{$safeName}</strong>, thank you for signing up for Monk IT X. Use the verification code below to confirm your account:
            </p>
            <div style="text-align: center; margin: 28px 0;">
                <div style="display: inline-block; background: #f3f4f6; border: 2px dashed #4f46e5; border-radius: 12px; padding: 16px 36px; font-size: 32px; font-weight: 800; letter-spacing: 6px; color: #4f46e5; font-family: monospace;">
                    {$safeOtp}
                </div>
            </div>
            <p style="margin: 0 0 8px; color: #6b7280; font-size: 13px; text-align: center;">
                This code expires in <strong>{$expiryMinutes} minutes</strong>. Never share this code with anyone.
            </p>
HTML;

        $textBody = "Hi {$toName},\n\nYour Monk IT X email verification code is: {$otpCode}\n\nThis code expires in {$expiryMinutes} minutes. Never share this code with anyone.";
        $html = self::wrapTemplate($subject, $content);
        return self::sendRaw($toEmail, $toName, $subject, $html, $textBody, true);
    }

    /**
     * Send Password Reset OTP Email (never includes reset links or logs OTP codes)
     */
    public static function sendPasswordResetOtp(
        string $toEmail,
        string $toName,
        string $otpCode,
        int $expiryMinutes = 5
    ): array {
        $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
        $safeOtp = htmlspecialchars($otpCode, ENT_QUOTES, 'UTF-8');
        $subject = "Your Monk IT X Password Reset Verification Code";
        $content = <<<HTML
            <h2 style="margin: 0 0 12px; color: #111827; font-size: 22px; font-weight: 700;">Password Reset Verification Code</h2>
            <p style="margin: 0 0 16px; color: #4b5563; font-size: 15px; line-height: 1.5;">
                Hi <strong>{$safeName}</strong>, we received a request to reset the password for your Monk IT X account. Enter the one-time verification code below to continue:
            </p>
            <div style="text-align: center; margin: 28px 0;">
                <div style="display: inline-block; background: #f3f4f6; border: 2px dashed #4f46e5; border-radius: 12px; padding: 16px 36px; font-size: 32px; font-weight: 800; letter-spacing: 6px; color: #4f46e5; font-family: monospace;">
                    {$safeOtp}
                </div>
            </div>
            <p style="margin: 0 0 8px; color: #6b7280; font-size: 13px; text-align: center;">
                This code expires in <strong>{$expiryMinutes} minutes</strong> and can only be used once.
            </p>
            <p style="margin: 12px 0 0; color: #9ca3af; font-size: 12px; text-align: center;">
                Never share this code with anyone. If you did not request a password reset, you can safely ignore this email.
            </p>
HTML;

        $textBody = "Hi {$toName},\n\nYour Monk IT X password reset verification code is: {$otpCode}\n\nThis code expires in {$expiryMinutes} minutes and can only be used once. If you did not request a password reset, please ignore this email.";

        $html = self::wrapTemplate($subject, $content);
        return self::sendRaw($toEmail, $toName, $subject, $html, $textBody, true);
    }

    /**
     * Send Email Change Verification OTP (never includes OTP in subject or logs)
     */
    public static function sendEmailChangeOtp(
        string $toEmail,
        string $toName,
        string $otpCode,
        int $expiryMinutes = 5
    ): array {
        $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
        $safeOtp = htmlspecialchars($otpCode, ENT_QUOTES, 'UTF-8');
        $subject = 'Your Monk IT X Email Change Verification Code';
        $content = <<<HTML
            <h2 style="margin: 0 0 12px; color: #111827; font-size: 22px; font-weight: 700;">Confirm Your New Email Address</h2>
            <p style="margin: 0 0 16px; color: #4b5563; font-size: 15px; line-height: 1.5;">
                Hi <strong>{$safeName}</strong>, use the verification code below to confirm changing your Monk IT X account email address:
            </p>
            <div style="text-align: center; margin: 28px 0;">
                <div style="display: inline-block; background: #f3f4f6; border: 2px dashed #4f46e5; border-radius: 12px; padding: 16px 36px; font-size: 32px; font-weight: 800; letter-spacing: 6px; color: #4f46e5; font-family: monospace;">
                    {$safeOtp}
                </div>
            </div>
            <p style="margin: 0 0 8px; color: #6b7280; font-size: 13px; text-align: center;">
                This code expires in <strong>{$expiryMinutes} minutes</strong> and can only be used once.
            </p>
HTML;

        $textBody = "Hi {$toName},\n\nYour Monk IT X email change verification code is: {$otpCode}\n\nThis code expires in {$expiryMinutes} minutes and can only be used once.";
        $html = self::wrapTemplate($subject, $content);
        return self::sendRaw($toEmail, $toName, $subject, $html, $textBody, true);
    }

    /**
     * Send Welcome Email
     */
    public static function sendWelcome(
        string $toEmail,
        string $toName,
        string $orgName,
        ?string $botName = null
    ): array {
        $subject = "Welcome to Monk IT X — Your AI Workspace is Ready";
        $appUrl = Config::get('APP_URL') ?: 'http://localhost:8080';
        $dashboardUrl = rtrim($appUrl, '/') . '/dashboard/';
        $botMention = $botName ? "<li style='margin-bottom: 8px;'>Your default AI assistant <strong>{$botName}</strong> has been created.</li>" : '';

        $content = <<<HTML
            <h2 style="margin: 0 0 12px; color: #111827; font-size: 22px; font-weight: 700;">Welcome to Monk IT X! 🚀</h2>
            <p style="margin: 0 0 16px; color: #4b5563; font-size: 15px; line-height: 1.5;">
                Hi <strong>{$toName}</strong>, your workspace <strong>{$orgName}</strong> is active and ready for use.
            </p>
            <ul style="color: #4b5563; font-size: 14px; line-height: 1.6; margin: 0 0 24px; padding-left: 20px;">
                {$botMention}
                <li style="margin-bottom: 8px;">Upload your company documents to build an intelligent knowledge base.</li>
                <li style="margin-bottom: 8px;">Embed the live chatbot widget on your website with one script tag.</li>
                <li style="margin-bottom: 8px;">Capture leads and analyze customer conversations in real time.</li>
            </ul>
            <div style="text-align: center; margin: 28px 0;">
                <a href="{$dashboardUrl}" style="display: inline-block; background: #4f46e5; color: #ffffff; text-decoration: none; font-size: 15px; font-weight: 600; padding: 14px 32px; border-radius: 8px;">
                    Go to Your Dashboard
                </a>
            </div>
HTML;

        $html = self::wrapTemplate($subject, $content);
        return self::sendRaw($toEmail, $toName, $subject, $html, true);
    }

    /**
     * Send Password Changed Security Alert
     */
    public static function sendPasswordChangedAlert(
        string $toEmail,
        string $toName,
        ?string $ip = null,
        ?string $userAgent = null
    ): array {
        $subject = "Security Alert: Your Monk IT X Password Was Changed";
        $timeStr = gmdate('Y-m-d H:i:s') . ' UTC';
        $ipStr = $ip ?: 'Unknown';

        $content = <<<HTML
            <h2 style="margin: 0 0 12px; color: #dc2626; font-size: 20px; font-weight: 700;">Security Alert: Password Changed</h2>
            <p style="margin: 0 0 16px; color: #4b5563; font-size: 15px; line-height: 1.5;">
                Hi <strong>{$toName}</strong>, the password for your Monk IT X account was recently updated.
            </p>
            <div style="background: #fef2f2; border-left: 4px solid #ef4444; padding: 12px 16px; border-radius: 4px; margin: 16px 0;">
                <p style="margin: 0 0 4px; color: #991b1b; font-size: 13px;"><strong>Time:</strong> {$timeStr}</p>
                <p style="margin: 0; color: #991b1b; font-size: 13px;"><strong>IP Address:</strong> {$ipStr}</p>
            </div>
            <p style="margin: 16px 0 0; color: #4b5563; font-size: 14px; line-height: 1.5;">
                If you made this change, no further action is required. If you did <strong>not</strong> make this change, please reset your password immediately or contact your platform administrator.
            </p>
HTML;

        $html = self::wrapTemplate($subject, $content);
        return self::sendRaw($toEmail, $toName, $subject, $html, true);
    }

    /**
     * Send Team Member Invitation Email
     */
    public static function sendTeamInvitation(
        string $toEmail,
        string $inviterName,
        string $orgName,
        string $roleName,
        string $inviteUrl
    ): array {
        $subject = "Invitation to join {$orgName} on Monk IT X";
        $content = <<<HTML
            <h2 style="margin: 0 0 12px; color: #111827; font-size: 22px; font-weight: 700;">You're Invited!</h2>
            <p style="margin: 0 0 16px; color: #4b5563; font-size: 15px; line-height: 1.5;">
                <strong>{$inviterName}</strong> has invited you to join the team at <strong>{$orgName}</strong> as a <strong>{$roleName}</strong> on Monk IT X.
            </p>
            <div style="text-align: center; margin: 30px 0;">
                <a href="{$inviteUrl}" style="display: inline-block; background: #4f46e5; color: #ffffff; text-decoration: none; font-size: 15px; font-weight: 600; padding: 14px 32px; border-radius: 8px;">
                    Accept Invitation
                </a>
            </div>
            <p style="margin: 0 0 8px; color: #6b7280; font-size: 13px; text-align: center;">
                This invitation link will expire in 7 days.
            </p>
HTML;

        $html = self::wrapTemplate($subject, $content);
        return self::sendRaw($toEmail, $toEmail, $subject, $html);
    }

    /**
     * Send Billing Invoice Receipt
     */
    public static function sendBillingInvoice(
        string $toEmail,
        string $toName,
        string $invoiceNumber,
        string $planName,
        float $amount,
        string $currency = 'INR',
        ?string $invoiceUrl = null
    ): array {
        $subject = "Invoice Receipt #{$invoiceNumber} — Monk IT X";
        $formattedAmount = ($currency === 'INR' ? '₹' : '$') . number_format($amount, 2);
        $dateStr = gmdate('F d, Y');
        $viewBtn = $invoiceUrl ? <<<HTML
            <div style="text-align: center; margin: 24px 0;">
                <a href="{$invoiceUrl}" style="display: inline-block; background: #4f46e5; color: #ffffff; text-decoration: none; font-size: 14px; font-weight: 600; padding: 12px 28px; border-radius: 6px;">
                    View Invoice
                </a>
            </div>
HTML : '';

        $content = <<<HTML
            <h2 style="margin: 0 0 12px; color: #111827; font-size: 22px; font-weight: 700;">Payment Successful</h2>
            <p style="margin: 0 0 16px; color: #4b5563; font-size: 15px; line-height: 1.5;">
                Hi <strong>{$toName}</strong>, thank you for your payment. Here is the summary of your subscription renewal:
            </p>
            <div style="background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 16px; margin: 20px 0;">
                <table style="width: 100%; border-collapse: collapse; font-size: 14px;">
                    <tr>
                        <td style="padding: 6px 0; color: #6b7280;">Invoice Number:</td>
                        <td style="padding: 6px 0; color: #111827; font-weight: 600; text-align: right;">{$invoiceNumber}</td>
                    </tr>
                    <tr>
                        <td style="padding: 6px 0; color: #6b7280;">Date:</td>
                        <td style="padding: 6px 0; color: #111827; text-align: right;">{$dateStr}</td>
                    </tr>
                    <tr>
                        <td style="padding: 6px 0; color: #6b7280;">Subscription Plan:</td>
                        <td style="padding: 6px 0; color: #111827; font-weight: 600; text-align: right;">{$planName}</td>
                    </tr>
                    <tr style="border-top: 1px solid #e5e7eb;">
                        <td style="padding: 10px 0 0; color: #111827; font-weight: 700; font-size: 16px;">Total Paid:</td>
                        <td style="padding: 10px 0 0; color: #4f46e5; font-weight: 700; font-size: 16px; text-align: right;">{$formattedAmount}</td>
                    </tr>
                </table>
            </div>
            {$viewBtn}
HTML;

        $html = self::wrapTemplate($subject, $content);
        return self::sendRaw($toEmail, $toName, $subject, $html, true);
    }

    /**
     * Send Lead Captured Notification
     */
    public static function sendLeadNotification(
        string $toEmail,
        string $agentName,
        string $leadName,
        ?string $leadEmail,
        ?string $leadPhone,
        ?string $leadMessage
    ): array {
        $subject = "🔥 New Lead Captured by {$agentName}: {$leadName}";
        $leadEmailDisplay = $leadEmail ?: 'Not provided';
        $leadPhoneDisplay = $leadPhone ?: 'Not provided';
        $leadMsgDisplay = $leadMessage ? htmlspecialchars($leadMessage) : 'No message provided';

        $content = <<<HTML
            <h2 style="margin: 0 0 12px; color: #111827; font-size: 22px; font-weight: 700;">New Lead Captured! 🎯</h2>
            <p style="margin: 0 0 16px; color: #4b5563; font-size: 15px; line-height: 1.5;">
                Your AI agent <strong>{$agentName}</strong> just collected a new lead:
            </p>
            <div style="background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 16px; margin: 16px 0;">
                <p style="margin: 0 0 8px; font-size: 14px; color: #111827;"><strong>Name:</strong> {$leadName}</p>
                <p style="margin: 0 0 8px; font-size: 14px; color: #111827;"><strong>Email:</strong> {$leadEmailDisplay}</p>
                <p style="margin: 0 0 8px; font-size: 14px; color: #111827;"><strong>Phone:</strong> {$leadPhoneDisplay}</p>
                <p style="margin: 0; font-size: 14px; color: #4b5563;"><strong>Initial Query:</strong> {$leadMsgDisplay}</p>
            </div>
HTML;

        $html = self::wrapTemplate($subject, $content);
        return self::sendRaw($toEmail, 'Workspace Admin', $subject, $html);
    }

    /**
     * Send System Notification
     */
    public static function sendSystemAlert(
        string $toEmail,
        string $subject,
        string $alertTitle,
        string $alertMessage,
        ?string $actionUrl = null,
        ?string $actionLabel = null
    ): array {
        $btnHtml = ($actionUrl && $actionLabel) ? <<<HTML
            <div style="text-align: center; margin: 24px 0;">
                <a href="{$actionUrl}" style="display: inline-block; background: #4f46e5; color: #ffffff; text-decoration: none; font-size: 14px; font-weight: 600; padding: 12px 28px; border-radius: 6px;">
                    {$actionLabel}
                </a>
            </div>
HTML : '';

        $content = <<<HTML
            <h2 style="margin: 0 0 12px; color: #111827; font-size: 20px; font-weight: 700;">{$alertTitle}</h2>
            <div style="color: #4b5563; font-size: 15px; line-height: 1.6; margin: 16px 0;">
                {$alertMessage}
            </div>
            {$btnHtml}
HTML;

        $html = self::wrapTemplate($subject, $content);
        return self::sendRaw($toEmail, 'User', $subject, $html);
    }

    /**
     * Wrap HTML content in standard branded responsive layout
     */
    private static function wrapTemplate(string $title, string $innerHtml): string
    {
        $appUrl = Config::get('APP_URL') ?: 'http://localhost:8080';
        $year = date('Y');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$title}</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f4f6f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; -webkit-font-smoothing: antialiased;">
    <table border="0" cellpadding="0" cellspacing="0" width="100%" style="table-layout: fixed;">
        <tr>
            <td align="center" style="padding: 40px 16px;">
                <table border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 580px; background-color: #ffffff; border-radius: 12px; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03); overflow: hidden; border: 1px solid #e5e7eb;">
                    <!-- Brand Header -->
                    <tr>
                        <td style="padding: 28px 36px; background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); text-align: center;">
                            <span style="font-size: 24px; font-weight: 800; color: #ffffff; letter-spacing: -0.5px;">Monk IT <span style="color: #60a5fa;">X</span></span>
                        </td>
                    </tr>
                    <!-- Main Body -->
                    <tr>
                        <td style="padding: 36px 36px 28px; background-color: #ffffff;">
                            {$innerHtml}
                        </td>
                    </tr>
                    <!-- Footer -->
                    <tr>
                        <td style="padding: 24px 36px; background-color: #f9fafb; border-top: 1px solid #f3f4f6; text-align: center;">
                            <p style="margin: 0 0 6px; color: #9ca3af; font-size: 12px;">
                                © {$year} Monk IT X. All rights reserved.
                            </p>
                            <p style="margin: 0; color: #9ca3af; font-size: 11px;">
                                You are receiving this email regarding your Monk IT X account or workspace.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
HTML;
    }

    /**
     * Direct pure-PHP SMTP socket client supporting TLS, SSL, STARTTLS, and AUTH LOGIN
     */
    private static function sendSmtpSocket(
        string $host,
        int $port,
        ?string $username,
        ?string $password,
        string $encryption,
        string $fromEmail,
        string $fromName,
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlBody,
        ?string $textBody = null,
        int $timeout = 15
    ): void {
        $timeout = max(5, min(60, $timeout));
        $useImplicitTls = $encryption === 'ssl' || $port === 465;
        $remoteTarget = $useImplicitTls ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";

        $isProduction = Config::isProduction();
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => $isProduction,
                'verify_peer_name' => $isProduction,
                'allow_self_signed' => !$isProduction,
            ]
        ]);

        $socket = @stream_socket_client($remoteTarget, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            throw new \RuntimeException("Could not connect to SMTP server {$host}:{$port} - {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, $timeout);

        self::expectSmtpResponse($socket, [220]);

        $clientHostname = gethostname() ?: 'localhost';
        self::writeSmtpCommand($socket, "EHLO {$clientHostname}");
        self::expectSmtpResponse($socket, [250]);

        if (!$useImplicitTls && $encryption === 'tls') {
            self::writeSmtpCommand($socket, 'STARTTLS');
            self::expectSmtpResponse($socket, [220]);

            $cryptoMethod = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            }

            if (!stream_socket_enable_crypto($socket, true, $cryptoMethod)) {
                throw new \RuntimeException('Failed to establish TLS encryption handshake');
            }

            self::writeSmtpCommand($socket, "EHLO {$clientHostname}");
            self::expectSmtpResponse($socket, [250]);
        }

        if (!empty($username) && !empty($password)) {
            self::writeSmtpCommand($socket, 'AUTH LOGIN');
            self::expectSmtpResponse($socket, [334]);

            self::writeSmtpCommand($socket, base64_encode($username));
            self::expectSmtpResponse($socket, [334]);

            self::writeSmtpCommand($socket, base64_encode($password));
            self::expectSmtpResponse($socket, [235]);
        }

        self::writeSmtpCommand($socket, "MAIL FROM:<{$fromEmail}>");
        self::expectSmtpResponse($socket, [250]);

        self::writeSmtpCommand($socket, "RCPT TO:<{$toEmail}>");
        self::expectSmtpResponse($socket, [250, 251]);

        self::writeSmtpCommand($socket, 'DATA');
        self::expectSmtpResponse($socket, [354]);

        $boundary = '=_mb_' . bin2hex(random_bytes(16));
        $date = date('r');
        $messageId = '<' . bin2hex(random_bytes(16)) . '@' . $clientHostname . '>';
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $encodedToName = '=?UTF-8?B?' . base64_encode($toName) . '?=';

        $plainText = $textBody ?: strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $htmlBody));

        $headers = [
            "Date: {$date}",
            "From: {$encodedFromName} <{$fromEmail}>",
            "To: {$encodedToName} <{$toEmail}>",
            "Subject: {$encodedSubject}",
            "Message-ID: {$messageId}",
            "MIME-Version: 1.0",
            "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
        ];

        $payload = implode("\r\n", $headers) . "\r\n\r\n";
        $payload .= "--{$boundary}\r\n";
        $payload .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $payload .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $payload .= chunk_split(base64_encode($plainText)) . "\r\n";
        $payload .= "--{$boundary}\r\n";
        $payload .= "Content-Type: text/html; charset=UTF-8\r\n";
        $payload .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $payload .= chunk_split(base64_encode($htmlBody)) . "\r\n";
        $payload .= "--{$boundary}--\r\n";
        $payload .= "\r\n.";

        self::writeSmtpCommand($socket, $payload);
        self::expectSmtpResponse($socket, [250]);

        self::writeSmtpCommand($socket, 'QUIT');
        fclose($socket);
    }

    private static function writeSmtpCommand($socket, string $command): void
    {
        $data = $command . "\r\n";
        $length = strlen($data);
        $written = 0;

        while ($written < $length) {
            $bytes = fwrite($socket, substr($data, $written));
            if ($bytes === false || $bytes === 0) {
                throw new \RuntimeException('Failed to write to SMTP server');
            }
            $written += $bytes;
        }
    }

    private static function expectSmtpResponse($socket, array $expectedCodes): string
    {
        $response = '';
        while (!feof($socket)) {
            $line = fgets($socket, 1024);
            if ($line === false) {
                break;
            }
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }

        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            throw new \RuntimeException("Unexpected SMTP response [{$code}]: " . trim($response));
        }

        return $response;
    }

    private static function logMail(string $tag, string $recipient, string $subject, string $details): void
    {
        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }

        $entry = sprintf(
            "[%s] %s Recipient: %s | Subject: %s | %s\n",
            date('Y-m-d H:i:s'),
            $tag,
            $recipient,
            $subject,
            substr(strip_tags($details), 0, 300)
        );

        @file_put_contents($logDir . '/mail.log', $entry, FILE_APPEND);
    }

    private static function logMailError(string $recipient, string $subject, string $error): void
    {
        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }

        $entry = sprintf(
            "[%s] [SMTP ERROR] Recipient: %s | Subject: %s | Error: %s\n",
            date('Y-m-d H:i:s'),
            $recipient,
            $subject,
            $error
        );

        @file_put_contents($logDir . '/mail_error.log', $entry, FILE_APPEND);
    }
}

