<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Services\TestContext;

/**
 * AWS S3 settings. Honest scope: Talimi does not store files on S3 today (the active disk is infrastructure
 * and the AWS SDK / Flysystem S3 adapter are not installed), so this integration manages the credentials and
 * the bucket reference and can check non-destructively that the bucket is reachable with them (an AWS SigV4
 * HEAD on the bucket). It never switches the storage driver and never moves files. Prefer an IAM role or an
 * externally managed credential where the host supports it: then leave the keys empty.
 */
class AwsStorageProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'aws_storage';
    }

    public function meta(): array
    {
        return [
            'name' => 'AWS storage (S3)',
            'description' => 'S3 bucket reference and credentials. Access check only: the application does not use S3 for files yet.',
            'category' => 'storage',
            'icon' => 'cloud',
            'order' => 110,
            'features' => ['bucket_access_check'],
            'criticality' => 'optional',
            'supports_enable' => false,
            'supports_test' => true,
            'documentation' => 'https://docs.aws.amazon.com/AmazonS3/latest/API/API_HeadBucket.html',
            'runtime_updates' => true,
            'external_setup' => 'Create a bucket and an IAM user/role limited to that bucket. Switching the application to S3 storage and migrating files needs a separate approved change (FILESYSTEM_DISK is infrastructure).',
            'schema_version' => 1,
            'status' => 'partial',
            'limitations' => 'No storage code path uses S3 yet; the AWS SDK is not installed.',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('access_key_id', 'Access key ID', 'secret', 'Leave empty when the host supplies an IAM role.', configPath: 'filesystems.disks.s3.key', envVar: 'AWS_ACCESS_KEY_ID', group: 'credentials'),
            new Field('secret_access_key', 'Secret access key', 'secret', '', configPath: 'filesystems.disks.s3.secret', envVar: 'AWS_SECRET_ACCESS_KEY', group: 'credentials'),
            new Field('region', 'Region', 'text', 'e.g. eu-central-1', rules: ['regex:/^[a-z]{2}-[a-z]+-[0-9]$/'], configPath: 'filesystems.disks.s3.region', envVar: 'AWS_DEFAULT_REGION', group: 'storage'),
            new Field('bucket', 'Bucket', 'text', '', rules: ['regex:/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/'], configPath: 'filesystems.disks.s3.bucket', envVar: 'AWS_BUCKET', group: 'storage'),
        ];
    }

    public function isConfigured(array $values): bool
    {
        return filled($values['region'] ?? null) && filled($values['bucket'] ?? null);
    }

    public function test(TestContext $context): TestResult
    {
        $region = (string) $context->value('region', '');
        $bucket = (string) $context->value('bucket', '');
        $key = (string) $context->value('access_key_id', '');
        $secret = (string) $context->value('secret_access_key', '');
        if ($region === '' || $bucket === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'Region and bucket are required.')], null, ErrorCategory::INVALID_CONFIGURATION, 'Missing region or bucket.');
        }
        if ($key === '' || $secret === '') {
            return TestResult::make(HealthStatus::UNSUPPORTED, [TestResult::check('configuration', 'warning', 'No access keys: an IAM role cannot be verified from here.')], null, null, 'Keys are empty; access through an IAM role is not tested.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'Region, bucket and keys are present.')];

        $host = "{$bucket}.s3.{$region}.amazonaws.com";
        $url = "https://{$host}/";
        $amzDate = gmdate('Ymd\THis\Z');
        $day = gmdate('Ymd');
        $payloadHash = hash('sha256', '');
        $canonical = "HEAD\n/\n\nhost:{$host}\nx-amz-content-sha256:{$payloadHash}\nx-amz-date:{$amzDate}\n\nhost;x-amz-content-sha256;x-amz-date\n{$payloadHash}";
        $scope = "{$day}/{$region}/s3/aws4_request";
        $toSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n".hash('sha256', $canonical);
        $signingKey = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', $region, hash_hmac('sha256', $day, 'AWS4'.$secret, true), true), true), true);
        $signature = hash_hmac('sha256', $toSign, $signingKey);
        $authorization = "AWS4-HMAC-SHA256 Credential={$key}/{$scope}, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature={$signature}";

        $start = microtime(true);
        try {
            $response = $context->guard->client($url, ["{$bucket}.s3.{$region}.amazonaws.com"])
                ->withHeaders(['x-amz-date' => $amzDate, 'x-amz-content-sha256' => $payloadHash, 'Authorization' => $authorization])
                ->head($url);
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($start), $context->secretValues);
        }
        $ms = $this->ms($start);

        return match (true) {
            $response->successful() => TestResult::make(HealthStatus::CONNECTED, array_merge($checks, [
                TestResult::check('authentication', 'ok', 'AWS accepted the signed request.'),
                TestResult::check('resource', 'ok', 'The bucket exists and is reachable with these keys (HeadBucket).'),
                TestResult::check('end_to_end', 'skipped', 'No object was written or read. The application does not store files on S3 yet.'),
            ]), $ms),
            $response->status() === 403 => TestResult::make(HealthStatus::PERMISSION_DENIED, array_merge($checks, [TestResult::check('permissions', 'failed', 'AWS denied access: the keys are wrong or lack s3:ListBucket on this bucket.')]), $ms, ErrorCategory::PERMISSION_DENIED, 'Access denied.'),
            $response->status() === 404 => TestResult::make(HealthStatus::NOT_CONFIGURED, array_merge($checks, [TestResult::check('resource', 'failed', 'The bucket was not found in this region.')]), $ms, ErrorCategory::INVALID_CONFIGURATION, 'Bucket not found.'),
            default => $this->fromResponse($response, $checks, $ms, $context->secretValues),
        };
    }
}
