<?php
/**
 * Plugin Name: Buku Induk
 * Plugin URI: https://github.com/drajathasan/slims-buku-induk
 * Description: Laporan Buku Induk (Master Book Report) komprehensif dengan filter lanjutan. Dioptimalkan untuk SLiMS 9.5 - 9.8.
 * Version: 2.0.0
 * Author: Heru Subekti & M.Zaemakhrus (Enhanced by AI)
 * Author URI: -
 */

use SLiMS\Plugins;

$plugins = Plugins::getInstance();

// Mendaftarkan menu pada modul reporting
$plugins->registerMenu('reporting', 'Buku Induk', __DIR__ . '/index.php');