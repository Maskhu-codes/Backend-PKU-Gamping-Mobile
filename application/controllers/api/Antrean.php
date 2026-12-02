<?php
defined('BASEPATH') or exit('No direct script access allowed');

use chriskacerguis\RestServer\RestController;

class Antrean extends RestController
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
        $authorization = $this->input->get_request_header('Authorization');
        if ($authorization && preg_match('/Bearer\s+(\S+)/', $authorization, $matches)) {
            $decoded = verify_jwt($matches[1]);
            if ($decoded) {
                return $decoded;
            }
        }

        $this->response(['status' => false, 'message' => 'Unauthorized Access'], RestController::HTTP_UNAUTHORIZED);
        return false;
    }

    public function status_get()
    {
        $decoded = $this->_verify();
        if (!$decoded) {
            return;
        }

        $fs_mr = isset($decoded->data->fs_mr) ? normalize_patient_mr($decoded->data->fs_mr) : null;
        if (!$fs_mr) {
            $this->response(['status' => false, 'message' => 'Pasien belum memiliki RM'], RestController::HTTP_BAD_REQUEST);
            return;
        }

        $fs_kd_antrian = trim((string) $this->get('fs_kd_antrian'));
        $metrics = fcm_fetch_active_booking_metrics($this->db, $fs_mr, $fs_kd_antrian);
        if (!empty($metrics['error'])) {
            $code = (int) ($metrics['code'] ?? RestController::HTTP_INTERNAL_SERVER_ERROR);
            $this->response(['status' => false, 'message' => $metrics['error']], $code);
            return;
        }

        $booking = $metrics['booking'];
        $status_pasien = $metrics['status_pasien'];
        $nomor_terakhir_dilayani = $metrics['nomor_terakhir_dilayani'];
        $jumlah_di_depan = $metrics['jumlah_di_depan'];

        try {
            fcm_evaluate_queue_reminders(
                $this->db_local,
                $decoded->data->fs_id ?? null,
                $fs_mr,
                $booking,
                $jumlah_di_depan,
                $status_pasien,
                $nomor_terakhir_dilayani
            );
        } catch (\Throwable $e) {
            log_message('error', 'Gagal evaluasi notif antrean: ' . $e->getMessage());
        }

        $this->response([
            'status' => true,
            'data' => [
                'antrean' => $booking,
                'sedang_dilayani' => $nomor_terakhir_dilayani,
                'nomor_terakhir_dilayani' => $nomor_terakhir_dilayani,
                'jumlah_di_depan' => $jumlah_di_depan,
                'lokasi_poli' => null,
                'status_pasien' => $status_pasien,
                'status_text' => [
                    0 => 'Booking, belum terdaftar',
                    1 => 'Terdaftar, menuju triage',
                    2 => 'Triage selesai, menunggu poli',
                    3 => 'Poli selesai, menuju farmasi',
                ][$status_pasien],
            ]
        ], RestController::HTTP_OK);
    }
}
