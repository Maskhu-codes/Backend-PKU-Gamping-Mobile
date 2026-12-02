<?php
defined('BASEPATH') or exit('No direct script access allowed');

if (!function_exists('send_otp_email')) {
    /**
     * Kirim kode OTP reset kata sandi ke email pasien.
     *
     * @param string $email
     * @param string $otp
     * @return bool
     */
    function send_otp_email($email, $otp)
    {
        $CI =& get_instance();
        $CI->load->library('email');

        $smtp_user  = getenv('SMTP_USER') ?: 'emailpengirim@gmail.com';
        $smtp_pass  = getenv('SMTP_PASS') ?: 'abcd efgh ijkl mnop';
        $from_email = getenv('SMTP_FROM_EMAIL') ?: 'noreply@pkugamping.com';
        $from_name  = getenv('SMTP_FROM_NAME') ?: 'RS PKU Muhammadiyah Gamping';

        $config = [
            'protocol'  => 'smtp',
            'smtp_host' => getenv('SMTP_HOST') ?: 'ssl://smtp.gmail.com',
            'smtp_port' => (int) (getenv('SMTP_PORT') ?: 465),
            'smtp_user' => $smtp_user,
            'smtp_pass' => $smtp_pass,
            'mailtype'  => 'html',
            'charset'   => 'utf-8',
            'newline'   => "\r\n",
        ];

        $CI->email->initialize($config);
        $CI->email->from($from_email, $from_name);
        $CI->email->to($email);
        $CI->email->subject('Kode OTP Reset Kata Sandi - RS PKU Gamping');
        $safe_otp = htmlspecialchars((string) $otp, ENT_QUOTES, 'UTF-8');
        $CI->email->message("
            <h3>Reset Kata Sandi</h3>
            <p>Kode OTP Anda adalah:</p>
            <h1 style='color: #1E40AF; letter-spacing: 8px;'>{$safe_otp}</h1>
            <p>Kode ini berlaku selama <strong>10 menit</strong>.</p>
            <p>Jika Anda tidak meminta reset kata sandi, abaikan email ini.</p>
            <br>
            <p>Salam,<br>RS PKU Muhammadiyah Gamping</p>
        ");

        return (bool) @$CI->email->send();
    }
}
