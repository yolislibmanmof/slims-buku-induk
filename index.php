<?php
/**
 * Buku Induk Report - v8.1 FINAL (Full Suite Edition)
 * Dual Mode + Print Resmi + Export Perpusnas + Dashboard + Date Range + Reactive UI
 * Compatible: SLiMS 9.5 - 9.8 | MySQL Strict Mode Safe
 */

if (defined('LIB') && function_exists('do_checkIP')) {
    require LIB . 'ip_based_access.inc.php';
    do_checkIP('smc');
    do_checkIP('smc-reporting');
}

if (defined('SB')) {
    require SB . 'admin/default/session.inc.php';
    require SB . 'admin/default/session_check.inc.php';
}

$can_read = utility::havePrivilege('reporting', 'r');
if (!$can_read) {
    die('<div class="errorBox">' . __('You don\'t have enough privileges to access this area!') . '</div>');
}

if (defined('SIMBIO')) {
    require SIMBIO . 'simbio_GUI/table/simbio_table.inc.php';
    require SIMBIO . 'simbio_GUI/paging/simbio_paging.inc.php';
    require SIMBIO . 'simbio_GUI/form_maker/simbio_form_element.inc.php';
    require SIMBIO . 'simbio_DB/datagrid/simbio_dbgrid.inc.php';
}
if (defined('MDLBS')) {
    require MDLBS . 'reporting/report_dbgrid.inc.php';
}

if (!class_exists('report_datagrid')) {
    die('<div class="errorBox">Plugin Buku Induk: API <b>report_datagrid</b> tidak ditemukan. Pastikan instalasi SLiMS 9.5 - 9.8 lengkap.</div>');
}
$bi_has_native_table = class_exists('\SLiMS\Table');

/* ================= KONFIGURASI CETAK RESMI ================= */
/* PENTING: ISI DATA DI BAWAH INI AGAR KOP SURAT TAMPIL RESMI */
$bi_print_config = array(
    'institution'  => 'PERPUSTAKAAN SEKOLAH/INSTANSI ANDA',
    'address'      => 'Jl. Alamat Lengkap, Kota, Kode Pos - Telp. (021) 123456',
    'logo_url'     => '',
    'doc_title'    => 'BUKU INDUK PERPUSTAKAAN',
    'signer_title' => 'Kepala Perpustakaan',
    'signer_name'  => 'NAMA KEPALA PERPUSTAKAAN, S.Sos.',
    'signer_nip'   => '19800101 200501 1 001',
);

/* ================= HELPERS ================= */
function currentPath() {
    $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : (isset($_SERVER['PHP_SELF']) ? $_SERVER['PHP_SELF'] : '');
    $path = parse_url($uri, PHP_URL_PATH);
    return ($path !== null && $path !== false && $path !== '') ? $path : $_SERVER['PHP_SELF'];
}

function httpQuery($query = []) {
    return http_build_query(array_merge($_GET, $query));
}

function e($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES);
}

function ex($s) {
    return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function bi_like($dbs, $v) {
    $v = str_replace(array('%', '_'), array('\%', '\_'), $dbs->escape_string(trim($v)));
    return '%' . $v . '%';
}

function bi_prefix($dbs, $v) {
    $v = str_replace(array('%', '_'), array('\%', '\_'), $dbs->escape_string(trim($v)));
    return $v . '%';
}

function bi_is_date($v) {
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) === 1;
}

function itemHasColumn($dbs, $col) {
    static $cols = null;
    if ($cols === null) {
        $cols = array();
        $q = $dbs->query('SHOW COLUMNS FROM item');
        while ($r = $q->fetch_assoc()) { $cols[] = $r['Field']; }
    }
    return in_array($col, $cols);
}

function rowNumber($obj_db, $array_data) {
    static $n = null;
    if ($n === null) {
        $per = isset($GLOBALS['bi_recs']) ? (int)$GLOBALS['bi_recs'] : 20;
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $n = ($page - 1) * $per;
    }
    $n++;
    return $n;
}

function bi_get_criteria($dbs, $report_mode) {
    $criteria = '';
    if (isset($_GET['title']) && !empty($_GET['title'])) {
        $keyword = trim($_GET['title']);
        $words = explode(' ', $keyword);
        $concat_sql = ' AND (';
        foreach ($words as $word) {
            if (trim($word) === '') continue;
            $like = bi_like($dbs, $word);
            $concat_sql .= " (b.title LIKE '" . $like . "' OR b.isbn_issn LIKE '" . $like . "') AND";
        }
        $criteria .= substr_replace($concat_sql, '', -4) . ')';
    }
    if (isset($_GET['author']) && !empty($_GET['author'])) {
        $criteria .= ' AND EXISTS (SELECT 1 FROM biblio_author AS ba3 INNER JOIN mst_author AS a3 ON ba3.author_id = a3.author_id WHERE ba3.biblio_id = b.biblio_id AND a3.author_name LIKE \'' . bi_like($dbs, $_GET['author']) . '\')';
    }
    if (isset($_GET['class']) && !empty($_GET['class'])) {
        $criteria .= ' AND b.classification LIKE \'' . bi_prefix($dbs, $_GET['class']) . '\'';
    }
    if (isset($_GET['publisher']) && !empty($_GET['publisher'])) {
        $criteria .= ' AND pb.publisher_name LIKE \'' . bi_like($dbs, $_GET['publisher']) . '\'';
    }
    if (isset($_GET['gmd']) && !empty($_GET['gmd'])) {
        $ids = '';
        foreach ($_GET['gmd'] as $id) { $id = (integer)$id; if ($id) $ids .= "$id,"; }
        $ids = rtrim($ids, ',');
        if ($ids) $criteria .= " AND b.gmd_id IN($ids)";
    }
    if (isset($_GET['collType']) && !empty($_GET['collType'])) {
        $ids = '';
        foreach ($_GET['collType'] as $id) { $id = (integer)$id; if ($id) $ids .= "$id,"; }
        $ids = rtrim($ids, ',');
        if ($ids) {
            if ($report_mode === 'item') $criteria .= " AND i.coll_type_id IN($ids)";
            else $criteria .= " AND EXISTS (SELECT 1 FROM item AS i3 WHERE i3.biblio_id = b.biblio_id AND i3.coll_type_id IN($ids))";
        }
    }
    if (isset($_GET['location']) && !empty($_GET['location'])) {
        $location = $dbs->escape_string(trim($_GET['location']));
        if ($report_mode === 'item') $criteria .= ' AND i.location_id=\'' . $location . '\'';
        else $criteria .= ' AND EXISTS (SELECT 1 FROM item AS i4 WHERE i4.biblio_id = b.biblio_id AND i4.location_id=\'' . $location . '\')';
    }
    if (isset($_GET['publishYear']) && !empty($_GET['publishYear'])) {
        $criteria .= ' AND b.publish_year LIKE \'' . bi_like($dbs, $_GET['publishYear']) . '\'';
    }
    if (isset($_GET['dateFrom']) && !empty($_GET['dateFrom']) && bi_is_date($_GET['dateFrom'])) {
        $df = $dbs->escape_string($_GET['dateFrom']);
        if ($report_mode === 'item') $criteria .= ' AND i.input_date >= \'' . $df . ' 00:00:00\'';
        else $criteria .= ' AND EXISTS (SELECT 1 FROM item AS i5 WHERE i5.biblio_id = b.biblio_id AND i5.input_date >= \'' . $df . ' 00:00:00\')';
    }
    if (isset($_GET['dateTo']) && !empty($_GET['dateTo']) && bi_is_date($_GET['dateTo'])) {
        $dt = $dbs->escape_string($_GET['dateTo']);
        if ($report_mode === 'item') $criteria .= ' AND i.input_date <= \'' . $dt . ' 23:59:59\'';
        else $criteria .= ' AND EXISTS (SELECT 1 FROM item AS i6 WHERE i6.biblio_id = b.biblio_id AND i6.input_date <= \'' . $dt . ' 23:59:59\')';
    }
    return $criteria;
}

function bi_item_meta($dbs) {
    $meta = array();
    $meta['has_inv']   = itemHasColumn($dbs, 'inventory_code');
    $meta['has_sup']   = itemHasColumn($dbs, 'supplier_id');
    $meta['has_price'] = itemHasColumn($dbs, 'price');
    $meta['author_sub'] = '(SELECT GROUP_CONCAT(a.author_name SEPARATOR \', \') FROM biblio_author AS ba2 INNER JOIN mst_author AS a ON ba2.author_id = a.author_id WHERE ba2.biblio_id = b.biblio_id)';
    $meta['table_spec'] = 'item AS i
        LEFT JOIN biblio AS b ON i.biblio_id = b.biblio_id
        LEFT JOIN mst_publisher AS pb ON b.publisher_id = pb.publisher_id
        LEFT JOIN mst_place AS pl ON b.publish_place_id = pl.place_id
        LEFT JOIN mst_gmd AS g ON b.gmd_id = g.gmd_id
        LEFT JOIN mst_item_status AS mis ON i.item_status_id = mis.item_status_id'
        . ($meta['has_sup'] ? ' LEFT JOIN mst_supplier AS s ON i.supplier_id = s.supplier_id' : '');
    return $meta;
}

$page_title   = 'Laporan Buku Induk';
$reportView   = isset($_GET['reportView']) ? true : false;
$printView    = isset($_GET['printView']) ? true : false;
$exportCSV    = isset($_GET['exportCSV']) ? true : false;
$exportXML    = isset($_GET['exportXML']) ? true : false;
$num_recs_show = 20;
$report_mode  = isset($_GET['report_mode']) ? $_GET['report_mode'] : 'item';

/* ================= VIEW: EXPORT CSV / XML (PERPUSNAS) ================= */
if ($exportCSV || $exportXML) {
    while (ob_get_level() > 0) { ob_end_clean(); }
    try {
        $meta = bi_item_meta($dbs);

        if ($exportCSV) {
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="buku_induk_' . $report_mode . '_' . date('Ymd_His') . '.csv"');
            header('Pragma: no-cache');
            echo "\xEF\xBB\xBF";
            $out = fopen('php://output', 'w');

            if ($report_mode === 'item') {
                $criteria = 'i.item_id > 0' . bi_get_criteria($dbs, 'item');
                $headers = array('No. Urut', 'No. Induk/Inventaris', 'Tgl. Pencatatan', 'Barcode/RFID', 'Judul Buku', 'Pengarang/Kreator', 'Edisi/Cetakan', 'Penerbit', 'Kota Terbit', 'Tahun', 'ISBN/ISSN', 'No. Panggil', 'Klasifikasi', 'Bahasa', 'Bentuk Fisik');
                if ($meta['has_sup'])   $headers[] = 'Asal/Sumber Perolehan';
                if ($meta['has_price']) $headers[] = 'Harga (Rp)';
                $headers[] = 'Status/Keterangan';
                fputcsv($out, $headers);

                $select = 'i.item_id, '
                    . ($meta['has_inv'] ? 'IFNULL(i.inventory_code, i.item_code)' : 'i.item_code') . ' AS no_induk, '
                    . 'DATE_FORMAT(i.input_date, \'%d/%m/%Y\') AS tgl_catat, i.item_code AS barcode, b.title AS judul, '
                    . $meta['author_sub'] . ' AS pengarang, IFNULL(b.edition, \'\') AS edisi, '
                    . 'IFNULL(pb.publisher_name, \'\') AS penerbit, IFNULL(pl.place_name, \'\') AS kota, '
                    . 'IFNULL(b.publish_year, \'\') AS tahun, IFNULL(b.isbn_issn, \'\') AS isbn, '
                    . 'IFNULL(b.call_number, \'\') AS nopang, IFNULL(b.classification, \'\') AS klas, '
                    . 'IFNULL(b.language_id, \'\') AS bahasa, IFNULL(g.gmd_name, \'\') AS bentuk'
                    . ($meta['has_sup'] ? ', IFNULL(s.supplier_name, \'\') AS sumber' : '')
                    . ($meta['has_price'] ? ', IFNULL(i.price, 0) AS harga' : '')
                    . ', IFNULL(mis.item_status_name, \'Tersedia\') AS status';
                $q = $dbs->query('SELECT ' . $select . ' FROM ' . $meta['table_spec'] . ' WHERE ' . $criteria . ' ORDER BY i.item_code ASC');
                $n = 0;
                while ($r = $q->fetch_assoc()) {
                    $n++;
                    $row = array($n, $r['no_induk'], $r['tgl_catat'], $r['barcode'], $r['judul'], $r['pengarang'], $r['edisi'], $r['penerbit'], $r['kota'], $r['tahun'], $r['isbn'], $r['nopang'], $r['klas'], $r['bahasa'], $r['bentuk']);
                    if ($meta['has_sup'])   $row[] = $r['sumber'];
                    if ($meta['has_price']) $row[] = $r['harga'];
                    $row[] = $r['status'];
                    fputcsv($out, $row);
                }
            } else {
                $criteria = 'b.biblio_id > 0' . bi_get_criteria($dbs, 'title');
                fputcsv($out, array('Judul', 'Jumlah Eksemplar', 'Pengarang', 'No. Panggil', 'ISBN/ISSN', 'Kota Terbit', 'Penerbit', 'Tahun', 'GMD', 'Tgl. Input'));
                $q = $dbs->query('SELECT b.title AS judul, (SELECT COUNT(*) FROM item i2 WHERE i2.biblio_id=b.biblio_id) AS kopi, '
                    . $meta['author_sub'] . ' AS pengarang, IFNULL(b.call_number, \'\') AS nopang, IFNULL(b.isbn_issn, \'\') AS isbn, '
                    . 'IFNULL(pl.place_name, \'\') AS kota, IFNULL(pb.publisher_name, \'\') AS penerbit, IFNULL(b.publish_year, \'\') AS tahun, '
                    . 'IFNULL(g.gmd_name, \'\') AS gmd, b.input_date AS tgl FROM '
                    . 'biblio AS b LEFT JOIN mst_publisher AS pb ON b.publisher_id=pb.publisher_id '
                    . 'LEFT JOIN mst_place AS pl ON b.publish_place_id=pl.place_id LEFT JOIN mst_gmd AS g ON b.gmd_id=g.gmd_id '
                    . 'WHERE ' . $criteria . ' ORDER BY b.call_number ASC');
                while ($r = $q->fetch_assoc()) {
                    fputcsv($out, array($r['judul'], $r['kopi'], $r['pengarang'], $r['nopang'], $r['isbn'], $r['kota'], $r['penerbit'], $r['tahun'], $r['gmd'], $r['tgl']));
                }
            }
            fclose($out);
            exit;
        }

        if ($exportXML) {
            $criteria = 'b.biblio_id > 0' . bi_get_criteria($dbs, 'title');
            $topic_sub = '(SELECT GROUP_CONCAT(t.topic SEPARATOR \'; \') FROM biblio_topic AS bt INNER JOIN mst_topic AS t ON bt.topic_id = t.topic_id WHERE bt.biblio_id = b.biblio_id)';
            $q = $dbs->query('SELECT b.biblio_id, b.title, b.isbn_issn, b.publish_year, b.classification, b.language_id, b.call_number, '
                . $meta['author_sub'] . ' AS pengarang, IFNULL(pb.publisher_name, \'\') AS penerbit, IFNULL(pl.place_name, \'\') AS kota, '
                . 'IFNULL(g.gmd_name, \'\') AS gmd, ' . $topic_sub . ' AS topik '
                . 'FROM biblio AS b LEFT JOIN mst_publisher AS pb ON b.publisher_id=pb.publisher_id '
                . 'LEFT JOIN mst_place AS pl ON b.publish_place_id=pl.place_id LEFT JOIN mst_gmd AS g ON b.gmd_id=g.gmd_id '
                . 'WHERE ' . $criteria . ' ORDER BY b.biblio_id ASC');

            $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
            $xml .= '<records xmlns:dc="http://purl.org/dc/elements/1.1/" generated="' . date('Y-m-d H:i:s') . '" application="SLiMS Buku Induk Plugin v8.1 FINAL">' . "\n";
            while ($r = $q->fetch_assoc()) {
                $xml .= "  <record>\n";
                $xml .= '    <dc:title>' . ex($r['title']) . "</dc:title>\n";
                if (!empty($r['pengarang'])) {
                    foreach (explode(', ', $r['pengarang']) as $auth) {
                        if (trim($auth) !== '') $xml .= '    <dc:creator>' . ex(trim($auth)) . "</dc:creator>\n";
                    }
                }
                if (!empty($r['classification'])) $xml .= '    <dc:subject>' . ex($r['classification']) . "</dc:subject>\n";
                if (!empty($r['topik'])) {
                    foreach (explode('; ', $r['topik']) as $tp) {
                        if (trim($tp) !== '') $xml .= '    <dc:subject>' . ex(trim($tp)) . "</dc:subject>\n";
                    }
                }
                if (!empty($r['penerbit'])) $xml .= '    <dc:publisher>' . ex($r['penerbit']) . "</dc:publisher>\n";
                if (!empty($r['kota']))     $xml .= '    <dc:coverage>' . ex($r['kota']) . "</dc:coverage>\n";
                if (!empty($r['publish_year'])) $xml .= '    <dc:date>' . ex($r['publish_year']) . "</dc:date>\n";
                if (!empty($r['gmd']))      $xml .= '    <dc:type>' . ex($r['gmd']) . "</dc:type>\n";
                if (!empty($r['isbn']))     $xml .= '    <dc:identifier>' . ex($r['isbn']) . "</dc:identifier>\n";
                $xml .= '    <dc:identifier>callnumber:' . ex($r['call_number']) . "</dc:identifier>\n";
                if (!empty($r['language_id'])) $xml .= '    <dc:language>' . ex($r['language_id']) . "</dc:language>\n";
                $xml .= "  </record>\n";
            }
            $xml .= '</records>' . "\n";

            header('Content-Type: application/xml; charset=UTF-8');
            header('Content-Disposition: attachment; filename="buku_induk_perpusnas_' . date('Ymd_His') . '.xml"');
            header('Pragma: no-cache');
            echo $xml;
            exit;
        }
    } catch (\Throwable $e) {
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'EXPORT ERROR: ' . $e->getMessage();
        exit;
    }
}

/* ================= VIEW: CETAK RESMI ================= */
if ($printView) {
    try {
        $meta     = bi_item_meta($dbs);
        $criteria = 'i.item_id > 0' . bi_get_criteria($dbs, 'item');

        $select = 'i.item_id, '
            . ($meta['has_inv'] ? 'IFNULL(i.inventory_code, i.item_code)' : 'i.item_code') . ' AS no_induk, '
            . 'DATE_FORMAT(i.input_date, \'%d/%m/%Y\') AS tgl_catat, i.item_code AS barcode, b.title AS judul, '
            . $meta['author_sub'] . ' AS pengarang, IFNULL(b.edition, \'-\') AS edisi, '
            . 'IFNULL(pb.publisher_name, \'-\') AS penerbit, IFNULL(pl.place_name, \'-\') AS kota, '
            . 'IFNULL(b.publish_year, \'-\') AS tahun, IFNULL(b.isbn_issn, \'-\') AS isbn, '
            . 'IFNULL(b.call_number, \'-\') AS nopang, IFNULL(b.classification, \'-\') AS klas, '
            . 'IFNULL(b.language_id, \'-\') AS bahasa, IFNULL(g.gmd_name, \'-\') AS bentuk'
            . ($meta['has_sup'] ? ', IFNULL(s.supplier_name, \'-\') AS sumber' : '')
            . ($meta['has_price'] ? ', i.price AS harga' : '')
            . ', IFNULL(mis.item_status_name, \'Tersedia\') AS status';

        $q  = $dbs->query('SELECT ' . $select . ' FROM ' . $meta['table_spec'] . ' WHERE ' . $criteria . ' ORDER BY i.item_code ASC');
        $tq = $dbs->query('SELECT COUNT(*), ' . ($meta['has_price'] ? 'SUM(IFNULL(i.price,0))' : '0') . ' FROM ' . $meta['table_spec'] . ' WHERE ' . $criteria);
        $td = $tq->fetch_row();
        $total_rows  = (int)$td[0];
        $total_price = (float)$td[1];

        $headers = array(__('No.'), __('No. Induk/Inventaris'), __('Tgl. Pencatatan'), __('Barcode/RFID'), __('Judul Buku'), __('Pengarang/Kreator'), __('Edisi/Cetakan'), __('Penerbit'), __('Kota'), __('Thn'), __('ISBN/ISSN'), __('No. Panggil'), __('Klasifikasi'), __('Bahasa'), __('Bentuk Fisik'));
        if ($meta['has_sup'])   $headers[] = __('Asal/Sumber');
        if ($meta['has_price']) $headers[] = __('Harga');
        $headers[] = __('Status/Ket.');

        $rows_html = '';
        $n = 0;
        while ($r = $q->fetch_assoc()) {
            $n++;
            $rows_html .= '<tr>';
            $rows_html .= '<td class="c">' . $n . '</td>';
            $rows_html .= '<td>' . e($r['no_induk']) . '</td>';
            $rows_html .= '<td class="c">' . e($r['tgl_catat']) . '</td>';
            $rows_html .= '<td>' . e($r['barcode']) . '</td>';
            $rows_html .= '<td>' . e($r['judul']) . '</td>';
            $rows_html .= '<td>' . e($r['pengarang']) . '</td>';
            $rows_html .= '<td>' . e($r['edisi']) . '</td>';
            $rows_html .= '<td>' . e($r['penerbit']) . '</td>';
            $rows_html .= '<td>' . e($r['kota']) . '</td>';
            $rows_html .= '<td class="c">' . e($r['tahun']) . '</td>';
            $rows_html .= '<td>' . e($r['isbn']) . '</td>';
            $rows_html .= '<td>' . e($r['nopang']) . '</td>';
            $rows_html .= '<td>' . e($r['klas']) . '</td>';
            $rows_html .= '<td class="c">' . e($r['bahasa']) . '</td>';
            $rows_html .= '<td>' . e($r['bentuk']) . '</td>';
            if ($meta['has_sup'])   $rows_html .= '<td>' . e($r['sumber']) . '</td>';
            if ($meta['has_price']) $rows_html .= '<td class="r">' . ((is_null($r['harga']) || (float)$r['harga'] <= 0) ? '-' : 'Rp ' . number_format((float)$r['harga'], 0, ',', '.')) . '</td>';
            $rows_html .= '<td>' . e($r['status']) . '</td>';
            $rows_html .= '</tr>';
        }
        if ($n == 0) {
            $rows_html = '<tr><td colspan="' . count($headers) . '" style="text-align:center;padding:10px;">' . __('No data available') . '</td></tr>';
        }

        $filters = array();
        if (!empty($_GET['title']))       $filters[] = __('Judul/ISBN') . ': ' . e($_GET['title']);
        if (!empty($_GET['author']))      $filters[] = __('Pengarang') . ': ' . e($_GET['author']);
        if (!empty($_GET['class']))       $filters[] = __('Klasifikasi') . ': ' . e($_GET['class']);
        if (!empty($_GET['publisher']))   $filters[] = __('Penerbit') . ': ' . e($_GET['publisher']);
        if (!empty($_GET['publishYear'])) $filters[] = __('Tahun') . ': ' . e($_GET['publishYear']);
        if (!empty($_GET['dateFrom']))    $filters[] = __('Dari') . ': ' . e($_GET['dateFrom']);
        if (!empty($_GET['dateTo']))      $filters[] = __('Sampai') . ': ' . e($_GET['dateTo']);
        if (!empty($_GET['gmd']) && is_array($_GET['gmd']))       $filters[] = 'GMD: ' . count(array_filter($_GET['gmd'])) . ' ' . __('selected');
        if (!empty($_GET['collType']) && is_array($_GET['collType'])) $filters[] = __('Tipe Koleksi') . ': ' . count(array_filter($_GET['collType'])) . ' ' . __('selected');
        if (!empty($_GET['location']))    $filters[] = __('Lokasi') . ' ✔';
        $filter_txt = $filters ? implode(' | ', $filters) : __('All records');

        $printed_by = isset($_SESSION['realname']) ? $_SESSION['realname'] : (isset($_SESSION['uid']) ? $_SESSION['uid'] : '-');
        $institution = ($bi_print_config['institution'] !== '') ? $bi_print_config['institution'] : (isset($sysconf['library_name']) ? $sysconf['library_name'] : '');
        $sign_name = ($bi_print_config['signer_name'] !== '') ? $bi_print_config['signer_name'] : '( .......................................... )';
        $sign_nip  = ($bi_print_config['signer_nip'] !== '') ? 'NIP. ' . $bi_print_config['signer_nip'] : 'NIP. ..........................................';

        $th_html = '';
        foreach ($headers as $h) { $th_html .= '<th>' . e($h) . '</th>'; }

        $content = '
        <style>
            @page { size: A4 landscape; margin: 8mm 6mm; }
            .bi-toolbar { position: sticky; top: 0; z-index: 99; background: #f8f9fa; padding: 10px; border-bottom: 1px solid #ddd; margin-bottom: 12px; }
            .bi-sheet { font-family: Arial, Helvetica, sans-serif; color: #000; }
            .kop { width: 100%; border-bottom: 3px double #000; padding-bottom: 6px; margin-bottom: 10px; }
            .kop .inst { font-size: 14px; font-weight: bold; text-transform: uppercase; }
            .kop .addr { font-size: 9px; }
            .bi-title { text-align: center; font-size: 12px; font-weight: bold; text-decoration: underline; margin: 8px 0; }
            .bi-meta { font-size: 9px; margin-bottom: 8px; }
            table.bi-main { width: 100%; border-collapse: collapse; font-size: 8px; }
            .bi-main th, .bi-main td { border: 1px solid #000; padding: 2px 3px; vertical-align: top; }
            .bi-main th { background: #e8e8e8 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; text-align: center; }
            .bi-main td.c { text-align: center; }
            .bi-main td.r { text-align: right; }
            .bi-total { margin: 8px 0; font-size: 9px; font-weight: bold; text-align: right; }
            .bi-sign { width: 45%; margin: 20px 0 0 auto; font-size: 10px; text-align: center; }
            .sign-space { height: 60px; }
            @media print { .no-print { display: none !important; } }
        </style>
        <div class="bi-toolbar no-print">
            <button onclick="window.print()" class="btn btn-primary">🖨️ ' . __('Cetak / Simpan PDF') . '</button>
            <button onclick="window.close()" class="btn btn-secondary">' . __('Tutup') . '</button>
            <small style="margin-left:10px;">' . __('Format kertas: A4 Landscape — header tabel otomatis berulang di setiap halaman.') . '</small>
        </div>
        <div class="bi-sheet">
            <table class="kop"><tr>
                ' . ($bi_print_config['logo_url'] !== '' ? '<td style="width:70px;"><img src="' . e($bi_print_config['logo_url']) . '" style="width:60px;height:60px;object-fit:contain;" alt="logo"/></td>' : '') . '
                <td style="text-align:center;">
                    <div class="inst">' . e($institution) . '</div>
                    <div class="addr">' . e($bi_print_config['address']) . '</div>
                </td>
            </tr></table>
            <div class="bi-title">' . e($bi_print_config['doc_title']) . '</div>
            <div class="bi-meta">
                ' . __('Filter') . ': ' . $filter_txt . '<br>
                ' . __('Total records') . ': ' . $total_rows . ' | ' . __('Dicetak oleh') . ': ' . e($printed_by) . ' | ' . date('d/m/Y H:i') . '
            </div>
            <table class="bi-main">
                <thead><tr>' . $th_html . '</tr></thead>
                <tbody>' . $rows_html . '</tbody>
            </table>
            <div class="bi-total">
                ' . __('Total Eksemplar') . ': ' . $total_rows .
                ($meta['has_price'] && $total_price > 0 ? ' &nbsp;|&nbsp; ' . __('Total Nilai Aset') . ': Rp ' . number_format($total_price, 0, ',', '.') : '') . '
            </div>
            <table class="bi-sign"><tr><td>
                ' . date('d F Y') . '<br>
                ' . __('Mengetahui') . ',<br>
                ' . e($bi_print_config['signer_title']) . ',<br>
                <div class="sign-space"></div>
                <strong>' . e($sign_name) . '</strong><br>
                ' . e($sign_nip) . '
            </td></tr></table>
        </div>';

    } catch (\Throwable $e) {
        $content = '<div class="errorBox" style="padding:15px;margin:10px;"><strong>' . __('Error') . ':</strong><br>' . e($e->getMessage()) . '</div>';
    }

    $page_title = 'Buku Induk - Cetak';
    if (defined('SB') && isset($sysconf['admin_template']['dir'])) {
        $tpl_path = SB . 'admin/' . $sysconf['admin_template']['dir'] . '/printed_page_tpl.php';
        if (file_exists($tpl_path)) { require $tpl_path; } else { echo $content; }
    } else {
        echo $content;
    }
    return;
}

/* ================= VIEW: FORM FILTER (REACTIVE UI) ================= */
if (!$reportView) {

    $stats_title_count = 0; $stats_item_count = 0; $stats_asset_value = 0; $stats_this_year = 0; $stats_has_price = false;
    try {
        $stats_has_price = itemHasColumn($dbs, 'price');
        $q_titles = $dbs->query("SELECT COUNT(*) FROM biblio");
        if ($q_titles) $stats_title_count = (int)$q_titles->fetch_row()[0];
        $q_items = $dbs->query("SELECT COUNT(*) FROM item");
        if ($q_items) $stats_item_count = (int)$q_items->fetch_row()[0];
        if ($stats_has_price) {
            $q_asset = $dbs->query("SELECT SUM(IFNULL(price, 0)) FROM item WHERE price > 0");
            if ($q_asset) $stats_asset_value = (float)$q_asset->fetch_row()[0];
        }
        $q_year = $dbs->query("SELECT COUNT(*) FROM item WHERE YEAR(input_date) = YEAR(CURDATE())");
        if ($q_year) $stats_this_year = (int)$q_year->fetch_row()[0];
    } catch (\Throwable $e) { /* abaikan */ }

    $bi_slims_ver = '';
    if (isset($sysconf['version'])) {
        $bi_slims_ver = is_array($sysconf['version']) ? implode('.', $sysconf['version']) : (string)$sysconf['version'];
    } elseif (defined('SENAYAN_VERSION')) {
        $bi_slims_ver = SENAYAN_VERSION;
    }
    ?>
    <style>
        .bi-mode{display:inline-block;border:2px solid #dee2e6;border-radius:10px;padding:10px 14px;cursor:pointer;background:#fff;margin-right:10px;vertical-align:top}
        .bi-mode input{margin-right:6px}
        .bi-mode:has(input:checked){border-color:#0d6efd;background:#e7f1ff}
        #biFilterCard .card-header{border-left:4px solid #0d6efd}
        #reportView{width:100%;border:1px solid #dee2e6;border-radius:6px;background:#fff}
        .bi-badge{background:#6c757d;color:#fff;border-radius:6px;padding:4px 8px;font-size:10px;margin-left:8px;vertical-align:middle}
        @media (prefers-color-scheme: dark) {
            .bi-mode{background:#23272b;border-color:#495057;color:#e9ecef}
            .bi-mode:has(input:checked){background:#0d3b66;border-color:#3d8bfd}
            #biFilterCard{background:#1b1f22;border-color:#343a40}
            #biFilterCard .card-header{background:#23272b !important;color:#e9ecef}
            #biLoading{background:#0d3b66;border-color:#3d8bfd;color:#fff}
            #reportView{border-color:#343a40}
        }
    </style>

    <div class="row mb-4">
        <div class="col-md-6 col-lg-3 mb-3">
            <div class="card bg-primary text-white h-100 shadow-sm"><div class="card-body">
                <h6 class="card-title text-uppercase small mb-2"><?php echo __('Total Judul Buku'); ?></h6>
                <h3 class="mb-0 font-weight-bold"><?php echo number_format($stats_title_count); ?></h3>
                <small class="opacity-75"><?php echo __('Koleksi unik di katalog'); ?></small>
            </div></div>
        </div>
        <div class="col-md-6 col-lg-3 mb-3">
            <div class="card bg-success text-white h-100 shadow-sm"><div class="card-body">
                <h6 class="card-title text-uppercase small mb-2"><?php echo __('Total Eksemplar Fisik'); ?></h6>
                <h3 class="mb-0 font-weight-bold"><?php echo number_format($stats_item_count); ?></h3>
                <small class="opacity-75"><?php echo __('Buku fisik yang tercatat'); ?></small>
            </div></div>
        </div>
        <div class="col-md-6 col-lg-3 mb-3">
            <div class="card bg-info text-white h-100 shadow-sm"><div class="card-body">
                <h6 class="card-title text-uppercase small mb-2"><?php echo __('Perolehan Tahun ' . date('Y')); ?></h6>
                <h3 class="mb-0 font-weight-bold"><?php echo number_format($stats_this_year); ?></h3>
                <small class="opacity-75"><?php echo __('Buku baru tahun ini'); ?></small>
            </div></div>
        </div>
        <div class="col-md-6 col-lg-3 mb-3">
            <div class="card bg-warning text-dark h-100 shadow-sm"><div class="card-body">
                <h6 class="card-title text-uppercase small mb-2"><?php echo __('Estimasi Nilai Aset'); ?></h6>
                <?php if ($stats_has_price && $stats_asset_value > 0): ?>
                    <h4 class="mb-0 font-weight-bold">Rp <?php echo number_format($stats_asset_value, 0, ',', '.'); ?></h4>
                    <small class="opacity-75"><?php echo __('Total nilai inventaris'); ?></small>
                <?php else: ?>
                    <h4 class="mb-0 font-weight-bold">Rp 0</h4>
                    <small class="text-danger"><?php echo __('(Isi kolom harga di modul Item untuk mengaktifkan)'); ?></small>
                <?php endif; ?>
            </div></div>
        </div>
    </div>

    <div class="card shadow-sm mb-3" id="biFilterCard">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <strong>🔎 <?php echo __('Report Filter'); ?><span class="bi-badge">SLiMS <?php echo e($bi_slims_ver); ?> • Plugin v8.1 FINAL</span></strong>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="biToggleFilter"><?php echo __('Sembunyikan'); ?></button>
        </div>
        <div class="card-body" id="biFilterBody">
            <form method="get" action="<?php echo currentPath(); ?>" target="reportView" id="biForm">
                <?php
                $bi_skip = array('reportView', 'printView', 'exportCSV', 'exportXML', 'applyFilter', 'moreFilter', 'page', 'title', 'author', 'class', 'publisher', 'publishYear', 'gmd', 'collType', 'location', 'report_mode', 'dateFrom', 'dateTo');
                foreach ($_GET as $key => $val) {
                    if (in_array($key, $bi_skip)) continue;
                    if (is_array($val)) {
                        foreach ($val as $v) echo '<input type="hidden" name="' . e($key) . '[]" value="' . e($v) . '"/>';
                    } else {
                        echo '<input type="hidden" name="' . e($key) . '" value="' . e($val) . '"/>';
                    }
                }
                ?>
                <div class="mb-3">
                    <label class="bi-mode">
                        <input type="radio" name="report_mode" value="item" <?php echo ($report_mode == 'item') ? 'checked' : ''; ?>>
                        <span>📚 <strong><?php echo __('Buku Induk Fisik'); ?></strong><br><small><?php echo __('18 kolom lengkap per eksemplar'); ?></small></span>
                    </label>
                    <label class="bi-mode">
                        <input type="radio" name="report_mode" value="title" <?php echo ($report_mode == 'title') ? 'checked' : ''; ?>>
                        <span>🗂️ <strong><?php echo __('Rekap Koleksi'); ?></strong><br><small><?php echo __('Kelompok per judul + jumlah kopi'); ?></small></span>
                    </label>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-2">
                        <label class="small text-muted mb-1">📖 <?php echo __('Judul/ISBN'); ?></label>
                        <?php echo simbio_form_element::textField('text', 'title', '', 'class="form-control"'); ?>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="small text-muted mb-1">✍️ <?php echo __('Pengarang'); ?></label>
                        <?php echo simbio_form_element::textField('text', 'author', '', 'class="form-control"'); ?>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="small text-muted mb-1">🔢 <?php echo __('Klasifikasi'); ?></label>
                        <?php echo simbio_form_element::textField('text', 'class', '', 'class="form-control"'); ?>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="small text-muted mb-1">🏢 <?php echo __('Penerbit'); ?></label>
                        <?php echo simbio_form_element::textField('text', 'publisher', '', 'class="form-control"'); ?>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="small text-muted mb-1">📆 <?php echo __('Dari Tgl. Pengadaan'); ?></label>
                        <input type="date" name="dateFrom" class="form-control" value="<?php echo e($_GET['dateFrom'] ?? ''); ?>"/>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="small text-muted mb-1">📆 <?php echo __('Sampai Tgl. Pengadaan'); ?></label>
                        <input type="date" name="dateTo" class="form-control" value="<?php echo e($_GET['dateTo'] ?? ''); ?>"/>
                    </div>
                    <div class="col-12 mb-2">
                        <small class="text-muted">⚡ <?php echo __('Preset laporan periodik'); ?>:</small>
                        <button type="button" class="btn btn-sm btn-outline-primary bi-preset" data-preset="month"><?php echo __('Bulan Ini'); ?></button>
                        <button type="button" class="btn btn-sm btn-outline-primary bi-preset" data-preset="quarter"><?php echo __('Triwulan Ini'); ?></button>
                        <button type="button" class="btn btn-sm btn-outline-primary bi-preset" data-preset="year"><?php echo __('Tahun Ini'); ?></button>
                        <button type="button" class="btn btn-sm btn-outline-secondary bi-preset" data-preset="all"><?php echo __('Semua Waktu'); ?></button>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="small text-muted mb-1">💿 <?php echo __('GMD (Bentuk Fisik)'); ?></label>
                        <?php
                        $gmd_q = $dbs->query('SELECT gmd_id, gmd_name FROM mst_gmd');
                        $gmd_options = array(array('0', __('ALL')));
                        while ($gmd_d = $gmd_q->fetch_row()) { $gmd_options[] = array($gmd_d[0], $gmd_d[1]); }
                        echo simbio_form_element::selectList('gmd[]', $gmd_options, '', 'multiple="multiple" size="4" class="form-control"');
                        ?>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="small text-muted mb-1">🗃️ <?php echo __('Tipe Koleksi'); ?></label>
                        <?php
                        $ct_q = $dbs->query('SELECT coll_type_id, coll_type_name FROM mst_coll_type');
                        $ct_options = array(array('0', __('ALL')));
                        while ($ct_d = $ct_q->fetch_row()) { $ct_options[] = array($ct_d[0], $ct_d[1]); }
                        echo simbio_form_element::selectList('collType[]', $ct_options, '', 'multiple="multiple" size="4" class="form-control"');
                        ?>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="small text-muted mb-1">📍 <?php echo __('Lokasi'); ?></label>
                        <?php
                        $loc_q = $dbs->query('SELECT location_id, location_name FROM mst_location');
                        $loc_options = array(array('0', __('ALL')));
                        while ($loc_d = $loc_q->fetch_row()) { $loc_options[] = array($loc_d[0], $loc_d[1]); }
                        echo simbio_form_element::selectList('location', $loc_options, '', 'class="form-control"');
                        ?>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="small text-muted mb-1">📅 <?php echo __('Tahun Terbit'); ?></label>
                        <?php echo simbio_form_element::textField('text', 'publishYear', '', 'class="form-control"'); ?>
                    </div>
                </div>
                <div class="mt-3 d-flex align-items-center flex-wrap">
                    <button type="submit" name="reportView" value="true" class="btn btn-primary mr-2 me-2 mb-2">🔄 <?php echo __('Apply Filter'); ?></button>
                    <button type="submit" name="printView" value="true" formtarget="_blank" class="btn btn-warning mr-2 me-2 mb-2">🖨️ <?php echo __('Cetak Buku Induk Resmi'); ?></button>
                    <button type="submit" name="exportCSV" value="1" formtarget="_blank" class="btn btn-success mr-2 me-2 mb-2">⬇️ <?php echo __('Export CSV'); ?></button>
                    <button type="submit" name="exportXML" value="1" formtarget="_blank" class="btn btn-info mr-2 me-2 mb-2">🌐 <?php echo __('Export XML Perpusnas'); ?></button>
                </div>
                <div class="text-muted small mt-1">
                    ⚡ <?php echo __('Filter diterapkan otomatis saat Anda mengetik / memilih.'); ?> &nbsp;•&nbsp;
                    ⬇️ CSV = <?php echo __('backup/Excel/stocktaking'); ?> &nbsp;•&nbsp; 🌐 XML = <?php echo __('metadata Dublin Core untuk Indonesia OneSearch'); ?>
                </div>
            </form>
        </div>
    </div>

    <div id="biLoading" style="display:none" class="alert alert-info py-2">⏳ <?php echo __('Memuat laporan…'); ?></div>
    <div class="dataListHeader" style="padding: 3px;"><span id="pagingBox"></span></div>
    <iframe name="reportView" id="reportView" src="<?php echo currentPath() . '?' . httpQuery(array('reportView' => 'true')); ?>" frameborder="0" style="height: 600px;"></iframe>

    <script>
    (function(){
        var form = document.getElementById('biForm');
        var iframe = document.getElementById('reportView');
        var loading = document.getElementById('biLoading');
        var toggleBtn = document.getElementById('biToggleFilter');
        var body = document.getElementById('biFilterBody');

        if (toggleBtn && body) {
            toggleBtn.addEventListener('click', function(){
                var hidden = (body.style.display === 'none');
                body.style.display = hidden ? '' : 'none';
                toggleBtn.textContent = hidden ? '<?php echo __('Tampilkan'); ?>' : '<?php echo __('Sembunyikan'); ?>';
                fitHeight();
            });
        }

        function fitHeight(){
            if (!iframe) return;
            var top = iframe.getBoundingClientRect().top;
            iframe.style.height = Math.max(400, window.innerHeight - top - 30) + 'px';
        }
        window.addEventListener('resize', fitHeight);
        fitHeight();

        if (!form || !iframe || typeof URLSearchParams === 'undefined' || typeof FormData === 'undefined') return;

        var t = null;
        function go(){
            if (loading) loading.style.display = '';
            var params = new URLSearchParams(new FormData(form));
            params.set('reportView', 'true');
            params.delete('printView');
            params.delete('exportCSV');
            params.delete('exportXML');
            iframe.src = form.action + '?' + params.toString();
        }
        iframe.addEventListener('load', function(){
            if (loading) loading.style.display = 'none';
            fitHeight();
        });
        form.addEventListener('input', function(ev){
            if (ev.target && ev.target.type === 'text') { clearTimeout(t); t = setTimeout(go, 700); }
        });
        form.addEventListener('change', function(){ clearTimeout(t); go(); });

        function ymd(d){ var m = d.getMonth() + 1, dd = d.getDate(); return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (dd < 10 ? '0' : '') + dd; }
        var presetBtns = document.querySelectorAll('.bi-preset');
        for (var i = 0; i < presetBtns.length; i++) {
            presetBtns[i].addEventListener('click', function(){
                var now = new Date();
                var p = this.getAttribute('data-preset');
                if (p === 'all') {
                    form.dateFrom.value = '';
                    form.dateTo.value = '';
                } else {
                    var from = null;
                    if (p === 'month')   from = new Date(now.getFullYear(), now.getMonth(), 1);
                    if (p === 'quarter') from = new Date(now.getFullYear(), Math.floor(now.getMonth() / 3) * 3, 1);
                    if (p === 'year')    from = new Date(now.getFullYear(), 0, 1);
                    form.dateFrom.value = ymd(from);
                    form.dateTo.value = ymd(now);
                }
                go();
            });
        }
    })();
    </script>
    <?php
    return;
}

/* ================= VIEW: DATAGRID (iframe) ================= */
ob_start();
try {
    $reportgrid = new report_datagrid();
    $author_sub = '(SELECT GROUP_CONCAT(a.author_name SEPARATOR \', \') FROM biblio_author AS ba2 INNER JOIN mst_author AS a ON ba2.author_id = a.author_id WHERE ba2.biblio_id = b.biblio_id)';

    if (isset($_GET['recsEachPage'])) {
        $r = (integer)$_GET['recsEachPage'];
        $num_recs_show = ($r >= 20 && $r <= 200) ? $r : $num_recs_show;
    }
    $GLOBALS['bi_recs'] = $num_recs_show;

    if ($report_mode === 'item') {
        $meta = bi_item_meta($dbs);
        $criteria = 'i.item_id > 0' . bi_get_criteria($dbs, 'item');

        $cols = array(
            'i.item_id',
            "'-' AS '" . __('No. Urut') . "'",
            ($meta['has_inv'] ? 'IFNULL(i.inventory_code, i.item_code)' : 'i.item_code') . ' AS \'' . __('No. Induk/Inventaris') . '\'',
            'i.input_date AS \'' . __('Tgl. Pencatatan') . '\'',
            'i.item_code AS \'' . __('Barcode/RFID') . '\'',
            'b.title AS \'' . __('Judul Buku') . '\'',
            $author_sub . ' AS \'' . __('Pengarang/Kreator') . '\'',
            'IFNULL(b.edition, \'-\') AS \'' . __('Edisi/Cetakan') . '\'',
            'IFNULL(pb.publisher_name, \'-\') AS \'' . __('Penerbit') . '\'',
            'IFNULL(pl.place_name, \'-\') AS \'' . __('Kota Terbit') . '\'',
            'IFNULL(b.publish_year, \'-\') AS \'' . __('Thn') . '\'',
            'IFNULL(b.isbn_issn, \'-\') AS \'' . __('ISBN/ISSN') . '\'',
            'IFNULL(b.call_number, \'-\') AS \'' . __('No. Panggil') . '\'',
            'IFNULL(b.classification, \'-\') AS \'' . __('Klasifikasi') . '\'',
            'b.language_id AS \'' . __('Bahasa') . '\'',
            'IFNULL(g.gmd_name, \'-\') AS \'' . __('Bentuk Fisik') . '\'',
        );
        if ($meta['has_sup'])   $cols[] = 'IFNULL(s.supplier_name, \'-\') AS \'' . __('Asal/Sumber Perolehan') . '\'';
        if ($meta['has_price']) $cols[] = 'IF(i.price > 0, CONCAT(\'Rp \', FORMAT(i.price, 0)), \'-\') AS \'' . __('Harga') . '\'';
        $cols[] = 'IFNULL(mis.item_status_name, \'Tersedia\') AS \'' . __('Status/Keterangan') . '\'';

        call_user_func_array(array($reportgrid, 'setSQLColumn'), $cols);
        $reportgrid->setSQLorder('i.item_code ASC');
        $reportgrid->invisible_fields = array(0);
        $reportgrid->modifyColumnContent(1, 'callback{rowNumber}');
        $table_spec = $meta['table_spec'];

    } else {
        $criteria = 'b.biblio_id > 0' . bi_get_criteria($dbs, 'title');
        $reportgrid->setSQLColumn(
            'b.biblio_id',
            'b.title AS \'' . __('Title') . '\'',
            '(SELECT COUNT(*) FROM item AS i2 WHERE i2.biblio_id = b.biblio_id) AS \'' . __('Copies') . '\'',
            $author_sub . ' AS \'' . __('Author') . '\'',
            'IFNULL(b.call_number, \'-\') AS \'' . __('Call Number') . '\'',
            'IFNULL(b.isbn_issn, \'-\') AS \'' . __('ISBN/ISSN') . '\'',
            'IFNULL(pl.place_name, \'-\') AS \'' . __('Publishing Place') . '\'',
            'IFNULL(pb.publisher_name, \'-\') AS \'' . __('Publisher') . '\'',
            'IFNULL(b.publish_year, \'-\') AS \'' . __('Publish Year') . '\'',
            'IFNULL(g.gmd_name, \'-\') AS \'' . __('GMD') . '\'',
            'b.input_date AS \'' . __('Tgl.Input') . '\''
        );
        $reportgrid->setSQLorder('b.call_number ASC, b.title ASC');
        $reportgrid->invisible_fields = array(0);
        $table_spec = 'biblio AS b
        LEFT JOIN mst_publisher AS pb ON b.publisher_id = pb.publisher_id
        LEFT JOIN mst_place AS pl ON b.publish_place_id = pl.place_id
        LEFT JOIN mst_gmd AS g ON b.gmd_id = g.gmd_id';
    }

    $reportgrid->setSQLCriteria($criteria);
    $reportgrid->show_spreadsheet_export = true;
    if (defined('AWB')) {
        $reportgrid->spreadsheet_export_btn = '<a href="' . AWB . 'modules/reporting/spreadsheet.php" class="s-btn btn btn-success" target="_blank">' . __('Export to spreadsheet format') . '</a>';
    }

    // ===== PERBAIKAN HEADER (ROOT-CAUSE FIX) =====
    // Simbio merender baris header dengan <td> (bukan <th>), sehingga semua
    // pendekatan berbasis <th> sebelumnya tidak pernah cocok.
    // Solusi resmi: isi property table_header_attr yang otomatis diterapkan
    // ke SETIAP sel header oleh simbio_table::printTable().
    // Inline style !important dijamin mengalahkan CSS template SLiMS apa pun.
    $reportgrid->table_header_attr = 'style="color:#212529 !important; font-weight:700 !important;"';

    echo $reportgrid->createDataGrid($dbs, $table_spec, $num_recs_show);

    echo '<script type="text/javascript">' . "\n";
    echo 'parent.$(\'#pagingBox\').html(\'' . str_replace(array("\n", "\r", "\t"), '', $reportgrid->paging_set) . '\');' . "\n";
    echo '</script>';

    if ($report_mode === 'item') {
        $meta2 = bi_item_meta($dbs);
        $xlsquery = 'SELECT i.item_code AS \'No. Induk\', i.input_date AS \'Tgl. Pencatatan\', b.title AS \'Judul\', ' .
            $author_sub . ' AS \'Pengarang\', IFNULL(pb.publisher_name, \'-\') AS \'Penerbit\', IFNULL(pl.place_name, \'-\') AS \'Kota\', ' .
            'IFNULL(b.publish_year, \'-\') AS \'Tahun\', IFNULL(b.isbn_issn, \'-\') AS \'ISBN\', IFNULL(b.call_number, \'-\') AS \'No. Panggil\', ' .
            'IFNULL(b.classification, \'-\') AS \'Klasifikasi\', b.language_id AS \'Bahasa\', IFNULL(g.gmd_name, \'-\') AS \'Bentuk Fisik\', ' .
            'IFNULL(mis.item_status_name, \'Tersedia\') AS \'Status\' FROM ' . $meta2['table_spec'] . ' WHERE ' . $criteria . ' ORDER BY i.item_code ASC';
    } else {
        $xlsquery = 'SELECT b.title AS \'Judul\', (SELECT COUNT(*) FROM item AS i2 WHERE i2.biblio_id = b.biblio_id) AS \'Eksemplar\', ' .
            $author_sub . ' AS \'Pengarang\', IFNULL(b.call_number, \'-\') AS \'No. Panggil\', IFNULL(b.isbn_issn, \'-\') AS \'ISBN\', ' .
            'IFNULL(pb.publisher_name, \'-\') AS \'Penerbit\', IFNULL(b.publish_year, \'-\') AS \'Tahun\' FROM ' . $table_spec . ' WHERE ' . $criteria . ' ORDER BY b.call_number ASC';
    }
    unset($_SESSION['xlsdata']);
    $_SESSION['xlsquery'] = $xlsquery;
    $_SESSION['tblout'] = 'buku_induk_' . $report_mode;

} catch (\Throwable $e) {
    echo '<div class="errorBox" style="padding:15px;margin:10px;"><strong>' . __('Error') . ':</strong><br>' . e($e->getMessage()) . '</div>';
}

$content = ob_get_clean();

if (defined('SB') && isset($sysconf['admin_template']['dir'])) {
    $tpl_path = SB . 'admin/' . $sysconf['admin_template']['dir'] . '/printed_page_tpl.php';
    if (file_exists($tpl_path)) { require $tpl_path; } else { echo $content; }
} else {
    echo $content;
}