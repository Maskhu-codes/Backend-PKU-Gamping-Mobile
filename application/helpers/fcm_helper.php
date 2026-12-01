<?php
defined('BASEPATH') or exit('No direct script access allowed');

use Firebase\JWT\JWT;

if (!function_exists('fcm_now_wib')) {
    /**
     * Mengembalikan waktu saat ini dalam zona waktu Asia/Jakarta (WIB)
     * agar evaluasi antrean tidak bergantung pada php.ini server (UTC).
     */
    function fcm_now_wib()
    {
        return new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
    }
}

if (!function_exists('fcm_get_credentials')) {
    /**
     * Memuat kredensial Google Service Account untuk FCM HTTP v1 API.
     */
    function fcm_get_credentials()
    {
        $path = getenv('FIREBASE_CREDENTIALS_PATH');
        if (!$path) {
            $fallback = 'C:/laragon/etc/firebase/pku-gamping-mobile-firebase-adminsdk.json';
            if (file_exists($fallback)) {
                $path = $fallback;
            }
        }
        if (!$path || !file_exists($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['project_id']) || empty($data['client_email']) || empty($data['private_key'])) {
            return null;
        }
        return $data;
    }
}

if (!function_exists('fcm_http_post')) {
    /**
     * Mengirim HTTP POST request via cURL dengan CA bundle lokal Laragon.
     */
    function fcm_http_post($url, array $headers, $body)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => $body,
        ]);
        $ini_ca = ini_get('curl.cainfo');
        $ca = (!empty($ini_ca) && file_exists($ini_ca))
            ? $ini_ca
            : (file_exists('C:/laragon/etc/ssl/cacert.pem') ? 'C:/laragon/etc/ssl/cacert.pem' : null);
        if ($ca !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $ca);
        }

        $response = curl_exec($ch);
        $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);
        curl_close($ch);
        return [$http_code, $response, $curl_err];
    }
}

if (!function_exists('fcm_get_access_token')) {
    /**
     * Membuat/mengambil OAuth2 access token untuk scope firebase.messaging.
     */
    function fcm_get_access_token($credentials)
    {
        $cache_file = APPPATH . 'cache/fcm_oauth_token.json';
        if (file_exists($cache_file)) {
            $cached = json_decode(@file_get_contents($cache_file), true);
            if (
                is_array($cached)
                && !empty($cached['access_token'])
                && !empty($cached['expires_at'])
                && (int) $cached['expires_at'] > (time() + 120)
            ) {
                return $cached['access_token'];
            }
        }

        $now = time();
        $jwt = JWT::encode([
            'iss'   => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now,
            'exp'   => $now + 3600,
        ], $credentials['private_key'], 'RS256');

        [$http_code, $response, $curl_err] = fcm_http_post(
            'https://oauth2.googleapis.com/token',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
            ])
        );

        if ($response === false || $http_code < 200 || $http_code >= 300) {
            log_message('error', 'FCM OAuth token gagal: HTTP ' . $http_code . ' ' . $curl_err . ' ' . (string) $response);
            return null;
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded) || empty($decoded['access_token'])) {
            return null;
        }

        $expires_in = isset($decoded['expires_in']) ? (int) $decoded['expires_in'] : 3600;
        @file_put_contents($cache_file, json_encode([
            'access_token' => $decoded['access_token'],
            'expires_at'   => time() + $expires_in,
        ]));

        return $decoded['access_token'];
    }
}

if (!function_exists('fcm_send_to_token')) {
    /**
     * Mengirim push notification ke 1 device token via FCM HTTP v1 API.
     */
    function fcm_send_to_token($token, $title, $body, $data = [])
    {
        $token = trim((string) $token);
        $fail = function ($error, $http_code = 0, $unregistered = false) {
            return ['ok' => false, 'http_code' => $http_code, 'unregistered' => $unregistered, 'error' => $error];
        };

        if ($token === '') return $fail('Empty token');
        $credentials = fcm_get_credentials();
        if (!$credentials) return $fail('Firebase credentials missing');
        $access_token = fcm_get_access_token($credentials);
        if (!$access_token) return $fail('OAuth token unavailable');

        $string_data = ['click_action' => 'FLUTTER_NOTIFICATION_CLICK'];
        foreach ($data as $k => $v) {
            $string_data[(string) $k] = is_scalar($v) ? (string) $v : json_encode($v);
        }

        $payload = [
            'message' => [
                'token'        => $token,
                'notification' => ['title' => (string) $title, 'body' => (string) $body],
                'data'         => $string_data,
                'android'      => [
                    'priority'     => 'HIGH',
                    'notification' => [
                        'channel_id' => 'pkug_antrean_channel',
                        'icon'       => 'ic_stat_pkug',
                        'color'      => '#004AAD',
                        'sound'      => 'default',
                    ],
                ],
            ],
        ];

        $url = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($credentials['project_id']) . '/messages:send';
        [$http_code, $response, $curl_err] = fcm_http_post(
            $url,
            ['Authorization: Bearer ' . $access_token, 'Content-Type: application/json'],
            json_encode($payload)
        );

        if ($response !== false && $http_code >= 200 && $http_code < 300) {
            return ['ok' => true, 'http_code' => $http_code, 'unregistered' => false, 'error' => null];
        }

        $resp_str = (string) $response;
        $unregistered = ($http_code === 404)
            || (strpos($resp_str, 'UNREGISTERED') !== false)
            || (strpos($resp_str, 'NotRegistered') !== false);

        log_message('error', 'FCM send gagal: HTTP ' . $http_code . ' ' . $curl_err . ' ' . $resp_str);
        return $fail($curl_err !== '' ? $curl_err : $resp_str, $http_code, $unregistered);
    }
}

if (!function_exists('fcm_format_tanggal_id')) {
    /**
     * Memformat YYYY-MM-DD menjadi label tanggal ringkas Bahasa Indonesia.
     */
    function fcm_format_tanggal_id($ymd)
    {
        $ts = strtotime((string) $ymd);
        if ($ts === false) {
            return (string) $ymd;
        }
        $bulan = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
            5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
            9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
        ];
        $m = (int) date('n', $ts);
        return date('d', $ts) . ' ' . ($bulan[$m] ?? date('M', $ts)) . ' ' . date('Y', $ts);
    }
}

if (!function_exists('fcm_dispatch_patient_notification')) {
    /**
     * Menyimpan notifikasi ke MySQL dan mengirimkannya ke perangkat pasien via FCM.
     */
    function fcm_dispatch_patient_notification($db_local, $params)
    {
        if (!$db_local) {
            return ['ok' => false, 'skipped' => false, 'error' => 'db_local unavailable'];
        }

        $fs_user_id = isset($params['fs_user_id']) ? trim((string) $params['fs_user_id']) : '';
        $fs_mr      = isset($params['fs_mr']) ? str_replace(['-', ' '], '', trim((string) $params['fs_mr'])) : '';
        $title      = trim((string) ($params['title'] ?? ''));
        $body       = trim((string) ($params['body'] ?? ''));
        $category   = trim((string) ($params['category'] ?? 'antrean'));
        $route      = trim((string) ($params['route'] ?? '/queue-detail'));
        $ref_key    = isset($params['ref_key']) ? trim((string) $params['ref_key']) : null;
        if ($ref_key === '') {
            $ref_key = null;
        }

        if ($title === '' || $body === '') {
            return ['ok' => false, 'skipped' => false, 'error' => 'Title/body required'];
        }

        if ($fs_user_id === '' && $fs_mr !== '') {
            $user = $db_local->query(
                "SELECT fs_id FROM ta_user_pasien WHERE REPLACE(REPLACE(fs_mr, '-', ''), ' ', '') = ? LIMIT 1",
                [$fs_mr]
            )->row_array();
            if ($user && !empty($user['fs_id'])) {
                $fs_user_id = $user['fs_id'];
            }
        }

        if ($fs_user_id === '') {
            return ['ok' => false, 'skipped' => true, 'error' => 'User account not found for MR'];
        }

        if ($ref_key !== null) {
            $exists = $db_local->query(
                "SELECT fn_id FROM ta_notifikasi_pasien WHERE fs_user_id = ? AND fs_ref_key = ? LIMIT 1",
                [$fs_user_id, $ref_key]
            )->row_array();
            if ($exists) {
                return ['ok' => true, 'skipped' => true, 'notif_id' => (int) $exists['fn_id']];
            }
        }

        $inserted = $db_local->query(
            "INSERT INTO ta_notifikasi_pasien (fs_user_id, fs_mr, fs_title, fs_body, fs_category, fs_route, fs_ref_key)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$fs_user_id, $fs_mr !== '' ? $fs_mr : null, $title, $body, $category, $route, $ref_key]
        );
        if (!$inserted) {
            return ['ok' => false, 'skipped' => false, 'error' => 'Failed saving notification'];
        }

        $notif_id = (int) $db_local->insert_id();
        $devices = $db_local->query(
            "SELECT fs_id, fs_fcm_token FROM ta_user_device WHERE fs_user_id = ? AND fb_is_active = 1",
            [$fs_user_id]
        )->result_array();

        $sent_count = 0;
        $errors = [];
        foreach ($devices as $dev) {
            $res = fcm_send_to_token($dev['fs_fcm_token'], $title, $body, [
                'notif_id' => $notif_id,
                'category' => $category,
                'route'    => $route,
                'ref_key'  => $ref_key ?? '',
            ]);
            if ($res['ok']) {
                $sent_count++;
            } else {
                if (!empty($res['unregistered'])) {
                    $db_local->query("UPDATE ta_user_device SET fb_is_active = 0 WHERE fs_id = ?", [$dev['fs_id']]);
                }
                $errors[] = $res['error'];
            }
        }

        if ($sent_count > 0) {
            $db_local->query("UPDATE ta_notifikasi_pasien SET fd_pushed_at = NOW() WHERE fn_id = ?", [$notif_id]);
        }

        return [
            'ok'         => true,
            'skipped'    => false,
            'notif_id'   => $notif_id,
            'sent_count' => $sent_count,
            'devices'    => count($devices),
            'errors'     => $errors,
        ];
    }
}

if (!function_exists('fcm_evaluate_queue_reminders')) {
    /**
     * Mengevaluasi aturan pengingat antrean (H-1, sisa <= 3 pasien, dan giliran dipanggil).
     */
    function fcm_evaluate_queue_reminders($db_local, $fs_user_id, $fs_mr, $booking, $jumlah_di_depan = null, $status_pasien = 0, $nomor_terakhir_dilayani = null)
    {
        if (!$db_local || !is_array($booking) || empty($booking['no_booking'])) {
            return [];
        }

        $results = [];
        $no_booking = trim((string) $booking['no_booking']);
        $no_urut    = isset($booking['no_urut']) ? (int) $booking['no_urut'] : 0;
        $nama_poli  = trim((string) ($booking['nama_poli'] ?? 'Poli Tujuan'));
        $nama_dokter = trim((string) ($booking['nama_dokter'] ?? ''));
        $tgl_periksa = trim((string) ($booking['tanggal_periksa'] ?? ''));
        $jam_mulai  = trim((string) ($booking['jam_mulai'] ?? ''));
        $now_wib    = fcm_now_wib();
        $today      = $now_wib->format('Y-m-d');
        $tomorrow   = $now_wib->modify('+1 day')->format('Y-m-d');
        $hour_wib   = (int) $now_wib->format('G');

        // 1. Pengingat H-1 sebelum jadwal pemeriksaan (mulai pukul 07:00 WIB agar pasti diterima H-1)
        if ($tgl_periksa === $tomorrow && $hour_wib >= 7) {
            $tgl_label = fcm_format_tanggal_id($tgl_periksa);
            $dokter_suffix = $nama_dokter !== '' ? " ({$nama_dokter})" : '';
            $jam_suffix = $jam_mulai !== '' ? " pukul {$jam_mulai} WIB" : '';
            $results[] = fcm_dispatch_patient_notification($db_local, [
                'fs_user_id' => $fs_user_id,
                'fs_mr'      => $fs_mr,
                'title'      => 'Pengingat Antrean Besok',
                'body'       => "Besok giliran periksa kamu: Antrean no. {$no_urut} di {$nama_poli}{$dokter_suffix}, {$tgl_label}{$jam_suffix}.",
                'category'   => 'jadwal',
                'route'      => '/queue-detail',
                'ref_key'    => 'queue_h1_' . $no_booking,
            ]);
        }

        // 2. Pergerakan antrean pada hari periksa (sisa <= 3 pasien sampai giliran dipanggil)
        if ($tgl_periksa === $today && $no_urut > 0) {
            $sudah_dipanggil = false;
            if ($nomor_terakhir_dilayani !== null && (int) $nomor_terakhir_dilayani >= $no_urut) {
                $sudah_dipanggil = true;
            } elseif ($jumlah_di_depan === 0 && ($nomor_terakhir_dilayani !== null || (int) $status_pasien >= 1)) {
                $sudah_dipanggil = true;
            }

            if ($sudah_dipanggil) {
                $results[] = fcm_dispatch_patient_notification($db_local, [
                    'fs_user_id' => $fs_user_id,
                    'fs_mr'      => $fs_mr,
                    'title'      => 'Giliran Antrean Kamu Sekarang!',
                    'body'       => "Antrean kamu nomor {$no_urut} di {$nama_poli} sudah dipanggil. Silakan segera menuju poli.",
                    'category'   => 'antrean',
                    'route'      => '/queue-detail',
                    'ref_key'    => 'queue_called_' . $no_booking,
                ]);
            } elseif ($jumlah_di_depan !== null && (int) $jumlah_di_depan >= 1 && (int) $jumlah_di_depan <= 3) {
                $sisa = (int) $jumlah_di_depan;
                $results[] = fcm_dispatch_patient_notification($db_local, [
                    'fs_user_id' => $fs_user_id,
                    'fs_mr'      => $fs_mr,
                    'title'      => 'Antrean Kamu Hampir Tiba',
                    'body'       => "Antrean kamu nomor {$no_urut} di {$nama_poli} tinggal {$sisa} pasien lagi. Silakan bersiap di ruang tunggu.",
                    'category'   => 'antrean',
                    'route'      => '/queue-detail',
                    'ref_key'    => 'queue_ahead_' . $no_booking . '_' . $sisa,
                ]);
            }
        }

        return $results;
    }
}

if (!function_exists('fcm_fetch_active_booking_metrics')) {
    /**
     * Mengambil booking aktif pasien dan menghitung jumlah antrean di depannya dari SIMRS.
     * Dipakai bersama oleh Antrean::status_get() dan Notifikasi controller agar query tidak duplikat.
     */
    function fcm_fetch_active_booking_metrics($db_simrs, $fs_mr, $fs_kd_antrian = '')
    {
        $today = fcm_now_wib()->format('Y-m-d');
        $sql_booking = "
            SELECT TOP 1
                a.FS_KD_TRS AS no_booking,
                a.FS_KD_TRS_ANTRIAN AS no_antrian,
                b.FN_NO_URUT AS no_urut,
                CONVERT(VARCHAR(10), a.FD_TGL_PERIKSA, 23) AS tanggal_periksa,
                a.FS_JAM_MULAI AS jam_mulai,
                a.FS_KD_LAYANAN AS fs_kd_layanan,
                c.FS_NM_LAYANAN AS nama_poli,
                a.FS_KD_PETUGAS_MEDIS AS fs_kd_petugas_medis,
                d.FS_NM_PEG AS nama_dokter
            FROM TA_TRS_BOOKING a
            LEFT JOIN TA_TRS_ANTRIAN b ON a.FS_KD_TRS_ANTRIAN = b.FS_KD_TRS
            LEFT JOIN TA_LAYANAN c ON a.FS_KD_LAYANAN = c.FS_KD_LAYANAN
            LEFT JOIN TD_PEG d ON a.FS_KD_PETUGAS_MEDIS = d.FS_KD_PEG
            WHERE a.FS_MR = ?
              AND a.FD_TGL_PERIKSA >= ?
              AND a.FD_TGL_VOID = '3000-01-01'";
        $params = [$fs_mr, $today];

        if ($fs_kd_antrian !== '') {
            $sql_booking .= " AND a.FS_KD_TRS_ANTRIAN = ?";
            $params[] = $fs_kd_antrian;
        }
        $sql_booking .= " ORDER BY a.FD_TGL_PERIKSA ASC, a.FS_JAM_MULAI ASC";

        $booking_query = $db_simrs->query($sql_booking, $params);
        if (!$booking_query) {
            return ['error' => 'Gagal mengambil data antrean', 'code' => 500];
        }

        $booking = $booking_query->row_array();
        if (!$booking) {
            return ['error' => 'Tidak ada antrean aktif untuk pasien ini', 'code' => 404];
        }

        $status_pasien = 0;
        $registration_query = $db_simrs->query(
            "SELECT FS_KD_REG FROM TA_REGISTRASI
             WHERE FS_KD_TRS_ANTRIAN = ? AND FD_TGL_VOID = '3000-01-01'",
            [$booking['no_antrian']]
        );
        if (!$registration_query) {
            return ['error' => 'Gagal mengambil status registrasi', 'code' => 500];
        }
        $registration = $registration_query->row_array();

        if ($registration) {
            $status_pasien = 1;
            $kd_reg = $registration['FS_KD_REG'];

            $triage_query = $db_simrs->query(
                "SELECT FS_KD_REG FROM PKU.dbo.TAC_ASES_PER2 WHERE FS_KD_REG = ?",
                [$kd_reg]
            );
            $medical_query = $db_simrs->query(
                "SELECT FS_KD_REG FROM PKU.dbo.TAC_RJ_MEDIS WHERE FS_KD_REG = ?",
                [$kd_reg]
            );
            if (!$triage_query || !$medical_query) {
                return ['error' => 'Gagal mengambil status pelayanan', 'code' => 500];
            }
            if ($triage_query->row_array()) {
                $status_pasien = 2;
            }
            if ($medical_query->row_array()) {
                $status_pasien = 3;
            }
        }

        $nomor_terakhir_dilayani = null;
        $jumlah_di_depan = null;
        if ($booking['tanggal_periksa'] === $today && $booking['no_urut'] !== null) {
            $current_query = $db_simrs->query(
                "SELECT TOP 1 c.FN_NO_URUT
                 FROM PKU.dbo.TAC_RJ_MEDIS a
                 LEFT JOIN TA_REGISTRASI b ON a.FS_KD_REG = b.FS_KD_REG
                 INNER JOIN TA_TRS_ANTRIAN c ON a.FS_KD_REG = c.FS_KD_REG
                 WHERE a.MDD = ?
                   AND a.FS_KD_MEDIS = ?
                   AND b.FS_KD_LAYANAN = ?
                   AND b.FD_TGL_VOID = '3000-01-01'
                 ORDER BY c.FN_NO_URUT DESC",
                [$today, $booking['fs_kd_petugas_medis'], $booking['fs_kd_layanan']]
            );
            $ahead_query = $db_simrs->query(
                "SELECT COUNT(DISTINCT q.FS_KD_TRS) AS jumlah
                 FROM TA_TRS_ANTRIAN q
                 LEFT JOIN TA_TRS_BOOKING b
                   ON b.FS_KD_TRS_ANTRIAN = q.FS_KD_TRS
                  AND b.FD_TGL_VOID = '3000-01-01'
                 LEFT JOIN TA_REGISTRASI r
                   ON r.FS_KD_TRS_ANTRIAN = q.FS_KD_TRS
                  AND r.FD_TGL_VOID = '3000-01-01'
                 LEFT JOIN PKU.dbo.TAC_RJ_MEDIS m ON m.FS_KD_REG = r.FS_KD_REG
                 WHERE q.FD_TGL_ANTRIAN = ?
                   AND q.FS_KD_LAYANAN = ?
                   AND q.FS_KD_PETUGAS_MEDIS = ?
                   AND q.FN_NO_URUT < ?
                   AND (b.FS_KD_TRS IS NOT NULL OR r.FS_KD_REG IS NOT NULL)
                   AND m.FS_KD_REG IS NULL",
                [$today, $booking['fs_kd_layanan'], $booking['fs_kd_petugas_medis'], $booking['no_urut']]
            );
            if (!$current_query || !$ahead_query) {
                return ['error' => 'Gagal mengambil informasi antrean', 'code' => 500];
            }
            $current = $current_query->row_array();
            $ahead = $ahead_query->row_array();
            $nomor_terakhir_dilayani = $current ? $current['FN_NO_URUT'] : null;
            $jumlah_di_depan = $ahead ? (int) $ahead['jumlah'] : null;
        }

        return [
            'error'                   => null,
            'booking'                 => $booking,
            'status_pasien'           => $status_pasien,
            'nomor_terakhir_dilayani' => $nomor_terakhir_dilayani,
            'jumlah_di_depan'         => $jumlah_di_depan,
        ];
    }
}
