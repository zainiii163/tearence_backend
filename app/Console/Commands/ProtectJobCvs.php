<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** Relocate legacy CV uploads without deleting their contents. */
class ProtectJobCvs extends Command
{
    protected $signature = 'jobs:protect-cvs {--apply : Copy, verify and move public CV files to private storage}';

    protected $description = 'Protect legacy job CV uploads and update owner/application references';

    public function handle(): int
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');
        $files = $public->allFiles('jobs/cv-files');
        $this->info(count($files).' legacy CV files found.');
        if (! $this->option('apply')) {
            return self::SUCCESS;
        }
        $moved = 0;
        foreach ($files as $path) {
            $contents = $public->get($path);
            $archive = 'private/legacy-job-cvs/'.hash('sha256', $path).'.'.pathinfo($path, PATHINFO_EXTENSION);
            if (! $private->put($archive, $contents) || hash('sha256', $private->get($archive)) !== hash('sha256', $contents)) {
                $this->error('Private archive verification failed. Public source preserved.');

                return self::FAILURE;
            }
            DB::transaction(function () use ($path, $contents, $private) {
                foreach (['job_seekers', 'job_applications'] as $table) {
                    foreach (['cv_file', 'cv_file_url'] as $column) {
                        if (! Schema::hasColumn($table, $column)) {
                            continue;
                        }
                        $rows = DB::table($table)->where($column, $path)->orWhere($column, 'like', '%/storage/'.$path)->get(['id', 'user_id', $column]);
                        foreach ($rows as $row) {
                            $target = 'private/job-cvs/'.$row->user_id.'/'.hash('sha256', $path).'.'.pathinfo($path, PATHINFO_EXTENSION);
                            if (! $private->put($target, $contents) || hash('sha256', $private->get($target)) !== hash('sha256', $contents)) {
                                throw new \RuntimeException('Private CV verification failed.');
                            }
                            DB::table($table)->where('id', $row->id)->update([$column => $target]);
                        }
                    }
                }
            });
            if (! $public->delete($path)) {
                $this->error('Could not remove a public CV copy. Private copy preserved.');

                return self::FAILURE;
            }
            $moved++;
        }
        $this->info($moved.' CV files protected; verified private archives retained.');

        return self::SUCCESS;
    }
}
