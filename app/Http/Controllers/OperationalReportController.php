<?php

namespace App\Http\Controllers;

use App\Services\OperationalReports;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OperationalReportController extends Controller
{
    public function index(Request $request, OperationalReports $reports): Response
    {
        $filters = $reports->filters($request->only('from', 'to', 'dataset'));
        $prepared = $reports->view($request->user(), $filters, LengthAwarePaginator::resolveCurrentPage(), $request->url());

        return Inertia::render('OperationalReport', [...$prepared, 'filters' => $filters, 'export_url' => route('admin.reports.export', $filters)]);
    }

    public function export(Request $request, OperationalReports $reports): StreamedResponse
    {
        $filters = $reports->filters($request->only('from', 'to', 'dataset'));
        $prepared = $reports->prepare($request->user(), $filters);

        return response()->streamDownload(function () use ($prepared): void {
            try {
                fpassthru($prepared['stream']);
            } finally {
                fclose($prepared['stream']);
            }
        }, $prepared['filename'], ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
