<?php

namespace App\Http\Controllers;

use App\Models\AutopilotReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Streams private autopilot ZIP reports to authenticated admin users.
 * Files live in the private (local) disk and must never be served via public storage.
 */
class AutopilotReportDownloadController extends Controller
{
    public function download(Request $request, int $id): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_if(!auth()->check() || !auth()->user()->isManager(), 403, 'Доступ запрещён.');

        $report = AutopilotReport::find($id);
        abort_if(!$report, 404, 'Отчёт не найден.');
        abort_if($report->status !== 'ready', 404, 'Отчёт ещё не готов или не существует.');

        $filePath = $report->file_path;

        // Path traversal protection: reject paths containing '..' or absolute paths
        abort_if(str_contains($filePath, '..') || str_starts_with($filePath, '/'), 400, 'Некорректный путь файла.');
        abort_if(!Storage::exists($filePath), 404, 'Файл не найден на диске.');

        $report->increment('download_count');

        $filename = basename($filePath);
        $size     = Storage::size($filePath);

        return response()->streamDownload(function () use ($filePath) {
            $stream = Storage::readStream($filePath);
            if (is_resource($stream)) {
                stream_copy_to_stream($stream, fopen('php://output', 'wb'));
                fclose($stream);
            }
        }, $filename, [
            'Content-Type'           => 'application/zip',
            'Content-Disposition'    => 'attachment; filename="' . $filename . '"',
            'Content-Length'         => $size,
            'Cache-Control'          => 'no-cache, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
