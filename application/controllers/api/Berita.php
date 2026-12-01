<?php
defined('BASEPATH') or exit('No direct script access allowed');

use chriskacerguis\RestServer\RestController;

class Berita extends RestController
{
    private $db_local;

    public function __construct()
    {
        parent::__construct();
        $this->db_local = $this->load->database('local', TRUE);
    }

    private function _positive_integer($parameter, $default, $maximum = null)
    {
        $value = $this->get($parameter);
        if ($value === null || $value === '') {
            return $default;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $value = filter_var($value, FILTER_VALIDATE_INT);
        if ($value === false || $value < 1 || ($maximum !== null && $value > $maximum)) {
            return false;
        }

        return $value;
    }

    public function list_get()
    {
        $page = $this->_positive_integer('page', 1);
        $per_page = $this->_positive_integer('per_page', 10, 50);
        if ($page === false || $per_page === false) {
            $this->response([
                'status' => false,
                'message' => 'Parameter page harus positif dan per_page harus antara 1 dan 50',
            ], RestController::HTTP_BAD_REQUEST);
            return;
        }

        $count_query = $this->db_local->query(
            "SELECT COUNT(*) AS total
             FROM tb_berita
             WHERE status_publikasi = ? AND tanggal_publikasi <= NOW()",
            ['published']
        );
        if (!$count_query) {
            $this->response([
                'status' => false,
                'message' => 'Gagal mengambil daftar berita',
            ], RestController::HTTP_INTERNAL_SERVER_ERROR);
            return;
        }

        $count = $count_query->row_array();
        $total = (int) $count['total'];
        $total_pages = (int) ceil($total / $per_page);
        $items = [];

        if ($page <= $total_pages) {
            $offset = ($page - 1) * $per_page;
            $news_query = $this->db_local
                ->select('id_berita, judul_berita, gambar_berita, tanggal_publikasi')
                ->from('tb_berita')
                ->where('status_publikasi', 'published')
                ->where('tanggal_publikasi <= NOW()', null, false)
                ->order_by('tanggal_publikasi', 'DESC')
                ->order_by('id_berita', 'DESC')
                ->limit($per_page, $offset)
                ->get();

            if (!$news_query) {
                $this->response([
                    'status' => false,
                    'message' => 'Gagal mengambil daftar berita',
                ], RestController::HTTP_INTERNAL_SERVER_ERROR);
                return;
            }

            $items = $news_query->result_array();
        }

        $this->response([
            'status' => true,
            'data' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'total_pages' => $total_pages,
            ],
        ], RestController::HTTP_OK);
    }

    public function detail_get()
    {
        $id_berita = $this->_positive_integer('id_berita', null);
        if ($id_berita === false || $id_berita === null) {
            $this->response([
                'status' => false,
                'message' => 'Parameter id_berita wajib berupa bilangan bulat positif',
            ], RestController::HTTP_BAD_REQUEST);
            return;
        }

        $news_query = $this->db_local
            ->select('id_berita, judul_berita, isi_berita, gambar_berita, tanggal_publikasi')
            ->from('tb_berita')
            ->where('id_berita', $id_berita)
            ->where('status_publikasi', 'published')
            ->where('tanggal_publikasi <= NOW()', null, false)
            ->get();

        if (!$news_query) {
            $this->response([
                'status' => false,
                'message' => 'Gagal mengambil detail berita',
            ], RestController::HTTP_INTERNAL_SERVER_ERROR);
            return;
        }

        $news = $news_query->row_array();
        if (!$news) {
            $this->response([
                'status' => false,
                'message' => 'Berita tidak ditemukan',
            ], RestController::HTTP_NOT_FOUND);
            return;
        }

        $this->response([
            'status' => true,
            'data' => $news,
        ], RestController::HTTP_OK);
    }
}
