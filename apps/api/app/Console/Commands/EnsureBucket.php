<?php

namespace App\Console\Commands;

use Aws\S3\S3Client;
use Illuminate\Console\Command;

class EnsureBucket extends Command
{
    protected $signature = 'storage:ensure-bucket';

    protected $description = 'Create the object storage bucket if it does not exist (local and CI)';

    public function handle(): int
    {
        $disk = config('filesystems.disks.s3');
        $client = new S3Client([
            'version' => 'latest',
            'region' => $disk['region'],
            'endpoint' => $disk['endpoint'],
            'use_path_style_endpoint' => $disk['use_path_style_endpoint'],
            'credentials' => ['key' => $disk['key'], 'secret' => $disk['secret']],
        ]);

        if (! $client->doesBucketExistV2($disk['bucket'])) {
            $client->createBucket(['Bucket' => $disk['bucket']]);
            $this->info("Created bucket {$disk['bucket']}.");
        }

        return self::SUCCESS;
    }
}
