<?php

namespace App\Http\Controllers;

use App\Services\EnrollmentRepeatReports;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EnrollmentRepeatReportController extends Controller
{
    private function filters(Request $request, EnrollmentRepeatReports $reports): array
    {
        $digits = array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789'));
        if (is_string($request->input('page'))) {
            $request->merge(['page' => strtr(trim($request->input('page')), $digits)]);
        }
        $request->validate(['page' => 'nullable|integer|between:1,1000000']);

        return $reports->filters($request->only('from', 'to', 'status'));
    }

    public function index(Request $request, EnrollmentRepeatReports $reports): Response
    {
        $filters = $this->filters($request, $reports);
        $result = $reports->view($request->user(), $filters, (int) ($request->input('page') ?? 1), $request->url());

        return Inertia::render('EnrollmentRepeatReport', [...$result, 'filters' => $filters, 'export_url' => route('admin.reports.enrollment-repeat.export', $filters)]);
    }

    public function export(Request $request, EnrollmentRepeatReports $reports): StreamedResponse
    {
        $prepared = $reports->prepare($request->user(), $this->filters($request, $reports));

        return response()->streamDownload(function () use ($prepared): void {
            try {
                fpassthru($prepared['stream']);
            } finally {
                fclose($prepared['stream']);
            }
        }, $prepared['filename'], ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
