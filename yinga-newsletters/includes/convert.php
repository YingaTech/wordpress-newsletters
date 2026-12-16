<?php
/**
 * Word (and other office files) to PDF with headless LibreOffice, which the YingaTech php-fpm image carries.
 * Only the PDF ever reaches the media library; the uploaded original is deleted once it's converted.
 */

defined('ABSPATH') || exit;

const YNL_CONVERTIBLE = ['doc', 'docx', 'odt', 'rtf'];

function ynl_soffice(): ?string
{
    static $path = false;
    if ($path === false) {
        $path = null;
        if (function_exists('proc_open')) {
            foreach (['/usr/bin/soffice', '/usr/local/bin/soffice', '/usr/lib/libreoffice/program/soffice'] as $p) {
                if (is_executable($p)) {
                    $path = $p;
                    break;
                }
            }
        }
    }

    return $path;
}

function ynl_can_convert(): bool
{
    return ynl_soffice() !== null;
}

/**
 * Convert $src to a PDF in a fresh temporary directory. Returns the PDF's path; the caller deletes it.
 * Each run gets its own LibreOffice profile, so two people uploading at once can't trip over its lock.
 */
function ynl_convert_to_pdf(string $src, string $ext): string|WP_Error
{
    $soffice = ynl_soffice();
    if (! $soffice) {
        return new WP_Error('ynl_no_converter', __('This server can\'t convert Word files yet. Please save it as a PDF and upload that.', 'yinga-newsletters'));
    }
    $dir = trailingslashit(get_temp_dir()) . 'ynl-' . wp_generate_password(12, false);
    if (! wp_mkdir_p($dir . '/profile')) {
        return new WP_Error('ynl_tmp', __('Couldn\'t make a temporary folder for the conversion.', 'yinga-newsletters'));
    }
    $in = "$dir/newsletter.$ext";
    copy($src, $in);

    if (function_exists('set_time_limit')) {
        set_time_limit(180);
    }
    $cmd = [$soffice, '--headless', '--norestore', '-env:UserInstallation=file://' . $dir . '/profile', '--convert-to', 'pdf', '--outdir', $dir, $in];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, ['HOME' => $dir, 'PATH' => '/usr/local/bin:/usr/bin:/bin']);
    if (! is_resource($proc)) {
        ynl_rmdir($dir);

        return new WP_Error('ynl_convert', __('Couldn\'t start the converter.', 'yinga-newsletters'));
    }
    // Give up after two minutes rather than leaving the upload hanging.
    $deadline = time() + 120;
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $log = '';
    while (($status = proc_get_status($proc))['running'] && time() < $deadline) {
        $log .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        usleep(200000);
    }
    if ($status['running']) {
        proc_terminate($proc, 9);
    }
    $log .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    $pdf = "$dir/newsletter.pdf";
    if (! is_file($pdf) || filesize($pdf) === 0) {
        ynl_rmdir($dir);
        error_log('Newsletters: conversion failed: ' . trim($log));

        return new WP_Error('ynl_convert', __('The Word file couldn\'t be converted. Please save it as a PDF and upload that.', 'yinga-newsletters'));
    }
    // Hand back a copy outside the work directory, so the directory (and profile) can go now.
    $out = wp_tempnam('newsletter.pdf');
    copy($pdf, $out);
    ynl_rmdir($dir);

    return $out;
}

function ynl_rmdir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/**
 * Put an uploaded or local file into the media library as a PDF named after the newsletter, converting it
 * first if it's a Word file. $file is a $_FILES-style entry (name, tmp_name). Returns the attachment ID.
 */
function ynl_import_file(array $file, string $label, DateTimeImmutable $date, string $title): int|WP_Error
{
    $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    if ($ext !== 'pdf' && ! in_array($ext, YNL_CONVERTIBLE, true)) {
        return new WP_Error('ynl_type', sprintf(__('%s isn\'t a PDF or Word file.', 'yinga-newsletters'), $file['name']));
    }
    $path = (string) $file['tmp_name'];
    $converted = null;
    if ($ext !== 'pdf') {
        $converted = ynl_convert_to_pdf($path, $ext);
        if (is_wp_error($converted)) {
            return $converted;
        }
        $path = $converted;
    } elseif (! str_starts_with((string) file_get_contents($path, false, null, 0, 5), '%PDF')) {
        return new WP_Error('ynl_type', sprintf(__('%s doesn\'t look like a PDF.', 'yinga-newsletters'), $file['name']));
    }

    require_once ABSPATH . 'wp-admin/includes/file.php';
    // e.g. newsletter-2026-12-13.pdf, or douglas-onchan-2026-12-13.pdf for a parish with several
    $name = sanitize_title($label) . '-' . $date->format('Y-m-d') . '.pdf';
    $tmp = wp_tempnam($name);
    copy($path, $tmp);
    if ($converted) {
        @unlink($converted);
    }
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $id = media_handle_sideload(['name' => $name, 'tmp_name' => $tmp], 0, trim($title . ' – ' . $label, ' –'));
    if (is_file($tmp)) {
        @unlink($tmp);
    }

    return $id;
}
