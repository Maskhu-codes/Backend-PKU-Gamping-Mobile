<?php
defined('BASEPATH') or exit('No direct script access allowed');

use chriskacerguis\RestServer\RestController;

class Notifikasi extends RestController
{
    private $db_local;

    public function __construct()
    {
        parent::__construct();
        $this->load->helper(['jwt', 'fcm']);
        $this->load->database();
        $this->db_local = $this->load->database('local', TRUE);
    }

    private function _verify()
    {
        $headers = $this->input->get_request_header('Authorization');
        if (!empty($headers) && preg_match('/Bearer\s+(\S+)/', $headers, $matches)) {
            $decoded = verify_jwt($matches[1]);
            if ($decoded) {
                return $decoded;
            }
        }
        $this->response(['status' => false, 'message' => 'Unauthorized Access'], RestController::HTTP_UNAUTHORIZED);
        return false;
    }

    /**
     * Mengevaluasi aturan pengingat antrean aktif untuk 1 pasien secara non-blocking.
     */
    private function _evaluateUserReminders($fs_id, $fs_mr)
    {
        if (!$fs_mr) return [];
        try {
            $metrics = fcm_fetch_active_booking_metrics($this->db, $fs_mr);
            if (!empty($metrics['error']) || empty($metrics['booking'])) {
                return [];
            }
            return fcm_evaluate_queue_reminders(
                $this->db_local,
                $fs_id,
                $fs_mr,
                $metrics['booking'],
                $metrics['jumlah_di_depan'],
                $metrics['status_pasien'],
                $metrics['nomor_terakhir_dilayani']
            );
        } catch (\Throwable $e) {
            log_message('error', 'Evaluasi notif antrean gagal: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * GET /api/notifikasi
     * Mengambil riwayat notifikasi antrean pasien sekaligus mengevaluasi pengingat antrean aktif.
     */
    public function index_get()
    {
        $decoded = $this->_verify();
        if (!$decoded) return;

        $fs_id = $decoded->data->fs_id;
        $fs_mr = isset($decoded->data->fs_mr) ? normalize_patient_mr($decoded->data->fs_mr) : null;
        $this->_evaluateUserReminders($fs_id, $fs_mr);

        $rows = $this->db_local->query(
            "SELECT fn_id, fs_title, fs_body, fs_category, fs_route, fs_ref_key, fb_is_read, fd_created_at
             FROM ta_notifikasi_pasien
             WHERE fs_user_id = ?
             ORDER BY fn_id DESC
             LIMIT 50",
            [$fs_id]
        )->result_array();

        $unread = 0;
        $items = [];
        foreach ($rows as $row) {
            $is_read = (int) $row['fb_is_read'] === 1;
            if (!$is_read) {
                $unread++;
            }
            $items[] = [
                'id'         => (string) $row['fn_id'],
                'title'      => $row['fs_title'],
                'message'    => $row['fs_body'],
                'category'   => $row['fs_category'],
                'route'      => $row['fs_route'] ?: '/queue-detail',
                'is_read'    => $is_read,
                'created_at' => $row['fd_created_at'],
            ];
        }

        $this->response([
            'status'       => true,
            'unread_count' => $unread,
            'data'         => $items,
        ], RestController::HTTP_OK);
    }

    /**
     * POST /api/notifikasi/read
     * Menandai 1 notifikasi atau semua notifikasi pasien sebagai telah dibaca.
     */
    public function read_post()
    {
        $decoded = $this->_verify();
        if (!$decoded) return;

        $fs_id = $decoded->data->fs_id;
        $all = (bool) $this->post('all');
        $fn_id = $this->post('fn_id') ?: $this->post('id');

        if ($all) {
            $this->db_local->query(
                "UPDATE ta_notifikasi_pasien SET fb_is_read = 1 WHERE fs_user_id = ? AND fb_is_read = 0",
                [$fs_id]
            );
        } elseif (!empty($fn_id)) {
            $this->db_local->query(
                "UPDATE ta_notifikasi_pasien SET fb_is_read = 1 WHERE fn_id = ? AND fs_user_id = ?",
                [(int) $fn_id, $fs_id]
            );
        } else {
            $this->response(['status' => false, 'message' => 'Parameter id atau all wajib diisi'], RestController::HTTP_BAD_REQUEST);
            return;
        }

        $this->response(['status' => true, 'message' => 'Notifikasi ditandai sudah dibaca'], RestController::HTTP_OK);
    }

    /**
     * Evaluasi pengingat antrean untuk semua pasien yang memiliki perangkat aktif.
     */
    private function _runQueueCheckAll()
    {
        $users = $this->db_local->query(
            "SELECT DISTINCT u.fs_id, u.fs_mr
             FROM ta_user_pasien u
             INNER JOIN ta_user_device d ON d.fs_user_id = u.fs_id AND d.fb_is_active = 1
             WHERE u.fb_is_active = 1 AND u.fs_mr IS NOT NULL AND u.fs_mr != ''"
        )->result_array();

        $checked = 0;
        $dispatched = 0;
        foreach ($users as $u) {
            $fs_mr = normalize_patient_mr($u['fs_mr']);
            if (!$fs_mr) {
                continue;
            }
            $checked++;
            foreach ($this->_evaluateUserReminders($u['fs_id'], $fs_mr) as $r) {
                if (!empty($r['ok']) && empty($r['skipped'])) {
                    $dispatched++;
                }
            }
        }
        return ['checked_users' => $checked, 'dispatched' => $dispatched];
    }

    /**
     * POST /api/notifikasi/cek-antrean
     * Mengecek antrean aktif seluruh perangkat terdaftar (atau pasien saat ini).
     */
    public function cekAntrean_post()
    {
        if (!is_cli()) {
            $decoded = $this->_verify();
            if (!$decoded) return;
        }

        $summary = $this->_runQueueCheckAll();
        $this->response([
            'status'  => true,
            'message' => 'Evaluasi pengingat antrean selesai',
            'data'    => $summary,
        ], RestController::HTTP_OK);
    }

    /**
     * Entry CLI untuk cron / Windows Task Scheduler:
     * php index.php api notifikasi cek_antrean_cli
     */
    public function cek_antrean_cli()
    {
        if (!is_cli()) {
            show_404();
            return;
        }
        $summary = $this->_runQueueCheckAll();
        echo json_encode(['status' => true, 'data' => $summary]) . PHP_EOL;
    }

    /**
     * POST /api/notifikasi/test
     * Endpoint khusus development untuk menguji push FCM langsung ke device/emulator user yang login.
     */
    public function test_post()
    {
        if (ENVIRONMENT === 'production') {
            $this->response(['status' => false, 'message' => 'Endpoint test tidak tersedia di production'], RestController::HTTP_FORBIDDEN);
            return;
        }

        $decoded = $this->_verify();
        if (!$decoded) return;

        $scenario = trim((string) ($this->post('scenario') ?: 'sisa2'));
        $fs_id    = $decoded->data->fs_id;
        $fs_mr    = isset($decoded->data->fs_mr) ? normalize_patient_mr($decoded->data->fs_mr) : '';

        $poli = 'Poli Anak';
        $no_urut = '5';
        if ($fs_mr) {
            $metrics = fcm_fetch_active_booking_metrics($this->db, $fs_mr);
            if (empty($metrics['error']) && !empty($metrics['booking'])) {
                $poli = trim((string) ($metrics['booking']['nama_poli'] ?? $poli));
                $no_urut = (string) ($metrics['booking']['no_urut'] ?? $no_urut);
            }
        }

        $templates = [
            'daftar' => [
                'title'    => 'Antrean Kamu Terdaftar',
                'body'     => "Antrean kamu nomor {$no_urut} di {$poli} hari ini pukul 09:00 WIB.",
                'category' => 'antrean',
            ],
            'h1' => [
                'title'    => 'Pengingat Antrean Besok',
                'body'     => "Besok giliran periksa kamu: Antrean no. {$no_urut} di {$poli} pukul 09:00 WIB.",
                'category' => 'jadwal',
            ],
            'sisa3' => [
                'title'    => 'Antrean Kamu Hampir Tiba',
                'body'     => "Antrean kamu nomor {$no_urut} di {$poli} tinggal 3 pasien lagi. Silakan bersiap di ruang tunggu.",
                'category' => 'antrean',
            ],
            'sisa2' => [
                'title'    => 'Antrean Kamu Hampir Tiba',
                'body'     => "Antrean kamu nomor {$no_urut} di {$poli} tinggal 2 pasien lagi. Silakan bersiap di ruang tunggu.",
                'category' => 'antrean',
            ],
            'sisa1' => [
                'title'    => 'Antrean Kamu Hampir Tiba',
                'body'     => "Antrean kamu nomor {$no_urut} di {$poli} tinggal 1 pasien lagi. Harap segera menuju ruang poli.",
                'category' => 'antrean',
            ],
            'dipanggil' => [
                'title'    => 'Giliran Antrean Kamu Sekarang!',
                'body'     => "Antrean kamu nomor {$no_urut} di {$poli} sudah dipanggil. Silakan segera menuju poli.",
                'category' => 'antrean',
            ],
            'batal' => [
                'title'    => 'Antrean Kamu Dibatalkan',
                'body'     => "Antrean kamu nomor {$no_urut} di {$poli} telah dibatalkan.",
                'category' => 'antrean',
            ],
        ];

        $chosen = $templates[$scenario] ?? $templates['sisa2'];
        $res = fcm_dispatch_patient_notification($this->db_local, [
            'fs_user_id' => $fs_id,
            'fs_mr'      => $fs_mr,
            'title'      => $chosen['title'],
            'body'       => $chosen['body'],
            'category'   => $chosen['category'],
            'route'      => '/queue-detail',
            'ref_key'    => 'test_' . $scenario . '_' . time(),
        ]);

        $this->response([
            'status'   => !empty($res['ok']),
            'scenario' => $scenario,
            'data'     => $res,
        ], !empty($res['ok']) ? RestController::HTTP_OK : RestController::HTTP_INTERNAL_SERVER_ERROR);
    }
}

