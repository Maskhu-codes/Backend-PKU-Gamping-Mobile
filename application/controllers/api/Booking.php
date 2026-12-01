<?php
defined('BASEPATH') OR exit('No direct script access allowed');

use chriskacerguis\RestServer\RestController;

class Booking extends RestController {

    private $db_local;

    public function __construct() {
        parent::__construct();
        $this->load->helper(['jwt', 'fcm']);
        $this->load->database();
        $this->db_local = $this->load->database('local', TRUE);
    }

    public function test_koneksi_get()
{
    if ($this->db->conn_id) {
        $this->response([
            'status' => true,
            'message' => 'Koneksi database berhasil',
            'database' => $this->db->database
        ], RestController::HTTP_OK);
    } else {
        $this->response([
            'status' => false,
            'message' => 'Koneksi database gagal'
        ], RestController::HTTP_INTERNAL_SERVER_ERROR);
    }
}

    private function _verify() {
        $headers = $this->input->get_request_header('Authorization');
        if (!empty($headers)) {
            if (preg_match('/Bearer\s(\S+)/', $headers, $matches)) {
                $token = $matches[1];
                $decoded = verify_jwt($token);
                if ($decoded) {
                    return $decoded;
                }
            }
        }
        $this->response(['status' => false, 'message' => 'Unauthorized Access'], RestController::HTTP_UNAUTHORIZED);
        return false;
    }

    public function simpan_post() {
        $decoded = $this->_verify();
        if (!$decoded) return;

        $fs_mr = isset($decoded->data->fs_mr) ? normalize_patient_mr($decoded->data->fs_mr) : null;
        $posted_mr = normalize_patient_mr($this->post('fs_mr'));
        $fd_tgl_lahir = trim((string)$this->post('fd_tgl_lahir'));
        $fs_kd_layanan = trim((string)$this->post('fs_kd_layanan'));
        $fs_kd_petugas_medis = trim((string)$this->post('fs_kd_petugas_medis'));
        $fn_hari = trim((string)$this->post('fn_hari'));
        $fd_tgl_antrian = trim((string)$this->post('fd_tgl_antrian'));
        $fs_kd_sesion_poli = trim((string)$this->post('fs_kd_sesion_poli'));
        $fs_jam_mulai = trim((string)$this->post('fs_jam_mulai'));

        if (empty($fs_mr) || empty($fd_tgl_lahir) || empty($fs_kd_layanan) || empty($fs_kd_petugas_medis) || empty($fd_tgl_antrian)) {
            $this->response(['status' => false, 'message' => 'Missing required fields'], RestController::HTTP_BAD_REQUEST);
            return;
        }

        if (empty($posted_mr) || $posted_mr !== $fs_mr) {
            $this->response(['status' => false, 'message' => 'Nomor MR tidak sesuai dengan akun yang sedang login'], RestController::HTTP_FORBIDDEN);
            return;
        }

        $today = date('Y-m-d');
        $timetoday = date('H:i:s');
        
        $fs_mr_full = $fs_mr;

        $q_mr = $this->db->query(
            "SELECT FS_MR, FD_TGL_LAHIR FROM TC_MR WHERE (FS_MR = ?) AND (FD_TGL_LAHIR = ?)",
            [$fs_mr_full, $fd_tgl_lahir]
        )->row_array();
        if (!$q_mr) {
            $this->response(['status' => false, 'message' => 'Nomor MR dan Tanggal Lahir Tidak Cocok'], RestController::HTTP_BAD_REQUEST);
            return;
        }

        $q_max = $this->db->query(
            "SELECT FN_MAX FROM TA_JADWAL_DOKTER WHERE (FS_KD_LAYANAN = ?) AND (FS_KD_DOKTER = ?) AND (FN_HARI = ?)",
            [$fs_kd_layanan, $fs_kd_petugas_medis, $fn_hari]
        )->row_array();
        $FN_MAX = $q_max ? $q_max['FN_MAX'] : 0;

        $q_daftar = $this->db->query(
            "SELECT COUNT(fs_kd_trs) fn_daftar FROM ta_trs_booking 
             WHERE fd_tgl_void='3000-01-01' AND fs_kd_layanan = ? AND fs_kd_petugas_medis = ? AND fd_tgl_periksa = ?",
            [$fs_kd_layanan, $fs_kd_petugas_medis, $fd_tgl_antrian]
        )->row_array();
        $fn_daftar = $q_daftar ? $q_daftar['fn_daftar'] : 0;

        if ($fn_daftar >= $FN_MAX) {
            $this->response(['status' => false, 'message' => 'Pasien Sudah Penuh'], RestController::HTTP_BAD_REQUEST);
            return;
        }

        $this->db->trans_start();

        $active_booking_query = $this->db->query(
            "SELECT TOP 1 FS_KD_TRS
             FROM TA_TRS_BOOKING WITH (UPDLOCK, HOLDLOCK)
             WHERE FS_MR = ? AND FD_TGL_PERIKSA >= ? AND FD_TGL_VOID = '3000-01-01'",
            [$fs_mr_full, $today]
        );
        if (!$active_booking_query) {
            $this->db->trans_rollback();
            $this->response(['status' => false, 'message' => 'Gagal memeriksa booking aktif'], RestController::HTTP_INTERNAL_SERVER_ERROR);
            return;
        }

        if ($active_booking_query->num_rows() > 0) {
            $this->db->trans_rollback();
            $this->response(['status' => false, 'message' => 'Anda masih memiliki booking aktif. Batalkan booking tersebut sebelum mendaftar lagi.'], RestController::HTTP_CONFLICT);
            return;
        }

        $q_urut = $this->db->query(
            "SELECT fn_no_urut FROM ta_no_antrian WHERE fd_tgl_antrian = ? AND fs_kd_layanan = ? AND fb_prioritas = 0 AND fs_kd_petugas_medis = ?",
            [$fd_tgl_antrian, $fs_kd_layanan, $fs_kd_petugas_medis]
        );
        if ($q_urut->num_rows() > 0) {
            $data_urut = $q_urut->row_array();
            $NOURUT = $data_urut['fn_no_urut'] + 1;
            $this->db->query(
                "UPDATE ta_no_antrian SET fn_no_urut = ? WHERE fd_tgl_antrian = ? AND fs_kd_layanan = ? AND fb_prioritas = 0 AND fs_kd_petugas_medis = ?",
                [$NOURUT, $fd_tgl_antrian, $fs_kd_layanan, $fs_kd_petugas_medis]
            );
        } else {
            $NOURUT = 1;
            $this->db->query(
                "INSERT INTO ta_no_antrian (fd_tgl_antrian, fs_kd_layanan, fn_no_urut, fb_prioritas, fs_kd_petugas_medis, fs_jam_mulai) 
                 VALUES (?, ?, ?, 0, ?, ?)",
                [$fd_tgl_antrian, $fs_kd_layanan, $NOURUT, $fs_kd_petugas_medis, $fs_jam_mulai]
            );
        }

        $q_antrian = $this->db->query("
            DECLARE @UpdatedTable TABLE (NewValue INT);
            SET NOCOUNT ON;
            UPDATE TZ_PARAMETER_NO
            SET FN_VALUE = FN_VALUE + 1
            OUTPUT INSERTED.FN_VALUE INTO @UpdatedTable
            WHERE FS_KD_PARAMETER = 'NOANTRIAN';
            SELECT NewValue AS FN_VALUE FROM @UpdatedTable
        ")->row_array();
        
        if (!$q_antrian) {
            $this->response(['status' => false, 'message' => 'Gagal generate No Antrian'], RestController::HTTP_INTERNAL_SERVER_ERROR);
            return;
        }
        $NOANTRIAN2 = $q_antrian['FN_VALUE'];
        $NOANTRIAN = 'AN' . substr($NOANTRIAN2 + 10000000, -7) . 'A';

        $q_booking = $this->db->query("
            DECLARE @UpdatedTable TABLE (NewValue INT);
            SET NOCOUNT ON;
            UPDATE TZ_PARAMETER_NO
            SET FN_VALUE = FN_VALUE + 1
            OUTPUT INSERTED.FN_VALUE INTO @UpdatedTable
            WHERE FS_KD_PARAMETER = 'NOBOOKING';
            SELECT NewValue AS FN_VALUE FROM @UpdatedTable
        ")->row_array();
        
        if (!$q_booking) {
            $this->response(['status' => false, 'message' => 'Gagal generate No Booking'], RestController::HTTP_INTERNAL_SERVER_ERROR);
            return;
        }
        $NOBOOKING2 = $q_booking['FN_VALUE'];
        $NOBOOKING = 'BO' . substr($NOBOOKING2 + 10000000, -7) . 'A';

        $q_px = $this->db->query(
            "SELECT FS_NM_PASIEN, FS_ALM_PASIEN, FS_TLP_PASIEN, FD_TGL_LAHIR FROM TC_MR WHERE FS_MR = ?",
            [$fs_mr_full]
        )->row_array();

        $px_nm        = $q_px ? $q_px['FS_NM_PASIEN'] : '';
        $px_alm       = $q_px ? $q_px['FS_ALM_PASIEN'] : '';
        $px_tlp       = $q_px ? $q_px['FS_TLP_PASIEN'] : '';
        $px_tgl_lahir = $q_px ? $q_px['FD_TGL_LAHIR'] : $fd_tgl_lahir;

        $this->db->query(
            "INSERT INTO ta_trs_booking (
                fs_kd_trs, fd_tgl_trs, fs_jam_trs, fs_kd_petugas, fs_mr, fs_nm_pasien_book, 
                fs_alm_pasien_book, fs_tlp_pasien_book, fd_tgl_lahir_book, fs_kd_layanan, 
                fs_kd_layanan2, fs_kd_layanan3, fs_kd_petugas_medis, fs_kd_petugas_medis2, 
                fs_kd_petugas_medis3, fd_tgl_periksa, fs_jam_periksa, fs_kd_sesion_poli, 
                fb_prioritas, fs_jam_mulai, fs_kd_sesion_poli2, fs_jam_mulai2, 
                fs_kd_sesion_poli3, fs_jam_mulai3, fs_kd_cara_booking_dk, fs_kd_trs_antrian
             ) VALUES (
                ?, ?, ?, 'TAMU', ?, ?, 
                ?, ?, ?, ?, 
                ' ', ' ', ?, ' ', 
                ' ', ?, '00:00:00', ?, 
                0, ?, ' ', '00:00', 
                ' ', '00:00', 'OL', ?
             )",
            [
                $NOBOOKING, $today, $timetoday, $fs_mr_full, $px_nm,
                $px_alm, $px_tlp, $px_tgl_lahir, $fs_kd_layanan,
                $fs_kd_petugas_medis, $fd_tgl_antrian, $fs_kd_sesion_poli, $fs_jam_mulai, $NOANTRIAN
            ]
        );

        $this->db->query(
            "INSERT INTO ta_trs_antrian (
                fs_kd_trs, fd_tgl_trs, fs_jam_trs, fs_kd_petugas, fs_mr, fs_nm_pasien_antrian, 
                fs_kd_layanan, fs_kd_petugas_medis, fd_tgl_antrian, fb_prioritas, fs_kd_sesion_poli, 
                fs_jam_mulai, fn_no_urut
             ) VALUES (
                ?, ?, ?, 'TAMU', ?, ?, 
                ?, ?, ?, 0, ?, 
                ?, ?
             )",
            [
                $NOANTRIAN, $today, $timetoday, $fs_mr_full, $px_nm,
                $fs_kd_layanan, $fs_kd_petugas_medis, $fd_tgl_antrian, $fs_kd_sesion_poli,
                $fs_jam_mulai, $NOURUT
            ]
        );

        $this->db->query(
            "INSERT INTO ta_trs_mr_mutasi (
                fs_kd_trs_buat, fs_mr, fs_kd_mutasi, fd_tgl_mutasi, fs_jam_mutasi, 
                fs_kd_petugas_medis, fs_kd_layanan, fd_tgl_praktek, fs_jam_praktek, 
                fs_kd_sesion_poli, fs_kd_petugas, fn_status
             ) VALUES (
                ?, ?, ?, ?, ?, 
                ?, ?, ?, ?, 
                ?, 'TAMU', 0
             )",
            [
                $NOBOOKING, $fs_mr_full, $NOBOOKING, $today, $timetoday,
                $fs_kd_petugas_medis, $fs_kd_layanan, $fd_tgl_antrian, $fs_jam_mulai,
                $fs_kd_sesion_poli
            ]
        );

        $this->db->trans_complete();

        if ($this->db->trans_status() === FALSE) {
            $this->response(['status' => false, 'message' => 'Gagal menyimpan booking'], RestController::HTTP_INTERNAL_SERVER_ERROR);
        } else {
            // Kirim push notification pendaftaran antrean (non-blocking terhadap respon sukses booking)
            try {
                $poli_row = $this->db->query("SELECT FS_NM_LAYANAN FROM TA_LAYANAN WHERE FS_KD_LAYANAN = ?", [$fs_kd_layanan])->row_array();
                $dokter_row = $this->db->query("SELECT FS_NM_PEG FROM TD_PEG WHERE FS_KD_PEG = ?", [$fs_kd_petugas_medis])->row_array();
                $nama_poli = $poli_row ? trim((string) $poli_row['FS_NM_LAYANAN']) : 'Poli Tujuan';
                $nama_dokter = $dokter_row ? trim((string) $dokter_row['FS_NM_PEG']) : '';
                $tgl_label = fcm_format_tanggal_id($fd_tgl_antrian);
                $jam_label = $fs_jam_mulai !== '' ? " pukul {$fs_jam_mulai} WIB" : '';
                $dokter_label = $nama_dokter !== '' ? " ({$nama_dokter})" : '';

                fcm_dispatch_patient_notification($this->db_local, [
                    'fs_user_id' => $decoded->data->fs_id ?? null,
                    'fs_mr'      => $fs_mr_full,
                    'title'      => 'Antrean Kamu Terdaftar',
                    'body'       => "Antrean kamu nomor {$NOURUT} di {$nama_poli}{$dokter_label} pada {$tgl_label}{$jam_label}.",
                    'category'   => 'antrean',
                    'route'      => '/queue-detail',
                    'ref_key'    => 'booking_created_' . $NOBOOKING,
                ]);
            } catch (\Throwable $e) {
                log_message('error', 'Gagal dispatch notif booking simpan: ' . $e->getMessage());
            }

            $this->response(['status' => true, 'message' => 'Booking berhasil', 'data' => ['no_booking' => $NOBOOKING, 'no_antrian' => $NOANTRIAN, 'no_urut' => $NOURUT]], RestController::HTTP_OK);
        }
    }

    public function aktif_get()
    {
        $decoded = $this->_verify();
        if (!$decoded) return;

        $fs_mr = isset($decoded->data->fs_mr) ? normalize_patient_mr($decoded->data->fs_mr) : null;
        if (empty($fs_mr)) {
            $this->response(['status' => false, 'message' => 'Pasien belum memiliki RM'], RestController::HTTP_BAD_REQUEST);
            return;
        }

        $fs_mr_full = $fs_mr;
        $today = date('Y-m-d');

        $sql = "
            SELECT TOP 1 
                a.fs_kd_trs AS no_booking,
                a.fs_kd_trs_antrian AS no_antrian,
                b.fn_no_urut AS no_urut,
                a.fd_tgl_periksa,
                a.fs_jam_mulai,
                a.fs_kd_layanan,
                a.fs_kd_petugas_medis,
                c.FS_NM_LAYANAN AS poliName,
                d.FS_NM_PEG AS dokterName
            FROM TA_TRS_BOOKING a
            LEFT JOIN TA_TRS_ANTRIAN b ON a.fs_kd_trs_antrian = b.fs_kd_trs
            LEFT JOIN TA_LAYANAN c ON a.fs_kd_layanan = c.FS_KD_LAYANAN
            LEFT JOIN TD_PEG d ON a.fs_kd_petugas_medis = d.FS_KD_PEG
            WHERE a.fs_mr = ? 
              AND a.fd_tgl_periksa >= ?
              AND a.fd_tgl_void = '3000-01-01'
            ORDER BY a.fd_tgl_periksa ASC
        ";

        $q = $this->db->query($sql, [$fs_mr_full, $today])->row_array();

        if ($q) {
            $this->response(['status' => true, 'data' => $q], RestController::HTTP_OK);
        } else {
            $this->response(['status' => false, 'message' => 'Tidak ada pendaftaran aktif'], RestController::HTTP_NOT_FOUND);
        }
    }

    public function batal_post()
    {
        $decoded = $this->_verify();
        if (!$decoded) {
            return;
        }

        $fs_mr = isset($decoded->data->fs_mr) ? normalize_patient_mr($decoded->data->fs_mr) : null;
        $fs_kd_trs = trim((string) $this->post('fs_kd_trs'));
        if (empty($fs_mr) || $fs_kd_trs === '') {
            $this->response(['status' => false, 'message' => 'Nomor booking wajib diisi'], RestController::HTTP_BAD_REQUEST);
            return;
        }

        $booking_info = $this->db->query(
            "SELECT TOP 1
                a.FS_KD_TRS AS no_booking,
                b.FN_NO_URUT AS no_urut,
                c.FS_NM_LAYANAN AS nama_poli,
                CONVERT(VARCHAR(10), a.FD_TGL_PERIKSA, 23) AS tanggal_periksa
             FROM TA_TRS_BOOKING a
             LEFT JOIN TA_TRS_ANTRIAN b ON a.FS_KD_TRS_ANTRIAN = b.FS_KD_TRS
             LEFT JOIN TA_LAYANAN c ON a.FS_KD_LAYANAN = c.FS_KD_LAYANAN
             WHERE a.FS_KD_TRS = ? AND a.FS_MR = ? AND a.FD_TGL_VOID = '3000-01-01'",
            [$fs_kd_trs, $fs_mr]
        )->row_array();

        $query = $this->db->query(
            "UPDATE TA_TRS_BOOKING
             SET FD_TGL_VOID = ?
             WHERE FS_KD_TRS = ? AND FS_MR = ? AND FD_TGL_VOID = '3000-01-01'",
            [date('Y-m-d'), $fs_kd_trs, $fs_mr]
        );
        if (!$query) {
            $this->response(['status' => false, 'message' => 'Gagal membatalkan booking'], RestController::HTTP_INTERNAL_SERVER_ERROR);
            return;
        }

        if ($this->db->affected_rows() === 0) {
            $this->response(['status' => false, 'message' => 'Booking aktif tidak ditemukan untuk pasien ini'], RestController::HTTP_NOT_FOUND);
            return;
        }

        try {
            $no_urut = ($booking_info && !empty($booking_info['no_urut'])) ? (int) $booking_info['no_urut'] : '';
            $nama_poli = ($booking_info && !empty($booking_info['nama_poli'])) ? trim((string) $booking_info['nama_poli']) : 'Poli Tujuan';
            $nomor_label = $no_urut !== '' ? " nomor {$no_urut}" : '';

            fcm_dispatch_patient_notification($this->db_local, [
                'fs_user_id' => $decoded->data->fs_id ?? null,
                'fs_mr'      => $fs_mr,
                'title'      => 'Antrean Kamu Dibatalkan',
                'body'       => "Antrean kamu{$nomor_label} di {$nama_poli} (kode booking {$fs_kd_trs}) telah dibatalkan.",
                'category'   => 'antrean',
                'route'      => '/queue-detail',
                'ref_key'    => 'booking_cancelled_' . $fs_kd_trs,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Gagal dispatch notif batal booking: ' . $e->getMessage());
        }

        $this->response(['status' => true, 'message' => 'Booking berhasil dibatalkan'], RestController::HTTP_OK);
    }
}
