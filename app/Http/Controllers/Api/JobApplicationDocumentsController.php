<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobApplication;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class JobApplicationDocumentsController extends Controller
{
    private function application(int $id): JobApplication
    {
        $application = JobApplication::with('job')->findOrFail($id);
        $userId = (int) auth('api')->id();
        abort_unless($userId && ($userId === (int) $application->user_id || $userId === (int) $application->job?->user_id), 403);

        return $application;
    }

    public function index(int $id)
    {
        $this->application($id);

        return response()->json(['success' => true, 'data' => DB::table('job_application_documents')->where('application_id', $id)->orderBy('id')->get(['id', 'name', 'customer_id', 'created_at'])]);
    }

    public function store(Request $request, int $id)
    {
        $this->application($id);
        $request->validate(['file' => 'required|file|mimes:pdf,doc,docx,txt|max:5120']);
        $path = $request->file('file')->store('private/job-applications/'.$id, 'local');
        try {
            $documentId = DB::table('job_application_documents')->insertGetId([
                'application_id' => $id, 'customer_id' => auth('api')->id(),
                'name' => mb_substr(basename($request->file('file')->getClientOriginalName()), 0, 255),
                'path' => $path, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        return response()->json(['success' => true, 'data' => ['id' => $documentId]], 201);
    }

    public function download(int $id, int $documentId)
    {
        $this->application($id);
        $document = DB::table('job_application_documents')->where('application_id', $id)->where('id', $documentId)->first();
        abort_unless($document && Storage::disk('local')->exists($document->path), 404);

        return Storage::disk('local')->download($document->path, $document->name, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function cv(int $id)
    {
        $application = $this->application($id);
        $path = $application->cv_file;
        abort_unless(is_string($path) && ! str_contains($path, '..') && ! str_contains($path, '://'), 404);
        $disk = str_starts_with($path, 'private/') ? 'local' : 'public';
        abort_unless(Storage::disk($disk)->exists($path), 404);

        return Storage::disk($disk)->download($path, 'application-cv.'.pathinfo($path, PATHINFO_EXTENSION), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
