<?php

declare(strict_types=1);

use Aws\CommandInterface;
use Aws\Middleware;
use CodePulse2020\FilamentMediaBrowser\Livewire\MediaBrowserModal;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Psr\Http\Message\RequestInterface;

it('manages media on a private S3 bucket in AWS Emulator', function () {
    $endpoint = getenv('MEDIA_BROWSER_S3_TEST_ENDPOINT');
    if ($endpoint === false || $endpoint === '') {
        $this->markTestSkipped('Run bash tests/run-aws-emulator.sh to include AWS Emulator.');
    }
    expect($endpoint)->toMatch('~\Ahttps://127\.0\.0\.1:[0-9]{1,5}\z~');

    $ca = getenv('MEDIA_BROWSER_AWS_EMULATOR_CA');
    $credentials = getenv('MEDIA_BROWSER_AWS_EMULATOR_CREDENTIALS');
    expect($ca !== false && is_readable($ca))->toBeTrue()
        ->and($credentials !== false && is_readable($credentials))->toBeTrue();

    $profile = parse_ini_file($credentials, true, INI_SCANNER_RAW)['default'] ?? [];
    $key = $profile['aws_access_key_id'] ?? '';
    $secret = $profile['aws_secret_access_key'] ?? '';
    expect($key !== '' && $secret !== '')->toBeTrue();

    $bucket = 'media-browser-'.Str::lower(Str::random(12));
    config()->set('filesystems.disks.media-test-s3', [
        'driver' => 's3',
        'key' => $key,
        'secret' => $secret,
        'region' => 'us-east-1',
        'bucket' => $bucket,
        'endpoint' => $endpoint,
        'use_path_style_endpoint' => true,
        'http' => ['verify' => $ca],
        'root' => 'fixtures',
        'throw' => true,
    ]);
    config()->set([
        'filament-media-browser.profile' => 's3-test-browser',
        'filament-media-browser.listing_limit' => 1,
        'media-upload.profiles.s3-test-browser' => [
            'disk' => 'media-test-s3',
            'directory' => 'media',
            'mimes' => ['image/jpeg'],
            'max_size' => 1024,
        ],
    ]);
    $this->actingAs(new User);

    $disk = Storage::disk('media-test-s3');
    $client = $disk->getClient();
    $writes = [];
    $client->getHandlerList()->appendSign(Middleware::tap(
        static function (CommandInterface $command, ?RequestInterface $request) use (&$writes): void {
            if ($command->getName() === 'PutObject' && $request !== null) {
                $writes[$command['Key']] = $request->hasHeader('x-amz-acl');
            }
        },
    ));
    $client->createBucket(['Bucket' => $bucket, 'ObjectOwnership' => 'BucketOwnerEnforced']);

    try {
        foreach (['a' => 'first', 'b' => 'second'] as $name => $content) {
            $client->putObject([
                'Bucket' => $bucket,
                'Key' => "fixtures/media/{$name}.jpg",
                'Body' => $content,
                'ContentType' => 'image/jpeg',
            ]);
        }
        $browser = Livewire::test(MediaBrowserModal::class)
            ->dispatch('open-media-browser', storeReference: true)
            ->assertHasNoErrors();

        $first = $browser->viewData('contents');
        expect(array_column($first['files'], 'path'))->toBe(['media/a.jpg'])
            ->and($first['hasNext'])->toBeTrue();
        $preview = Http::withOptions(['verify' => $ca])->timeout(5)->get($first['files'][0]['url']);
        expect($preview->status())->toBe(200)
            ->and($preview->body())->toBe('first');

        $ownership = $client->getBucketOwnershipControls(['Bucket' => $bucket]);
        expect($ownership['OwnershipControls']['Rules'][0]['ObjectOwnership'])->toBe('BucketOwnerEnforced');

        $command = $client->getCommand('GetObject', [
            'Bucket' => $bucket,
            'Key' => 'fixtures/media/a.jpg',
        ]);
        $expiredUrl = (string) $client->createPresignedRequest(
            $command,
            '+1 minute',
            ['start_time' => time() - 120],
        )->getUri();
        $expired = Http::withOptions(['verify' => $ca])->timeout(5)->get($expiredUrl);
        expect($expired->status())->toBe(403);

        $browser->call('nextListingPage');
        expect(array_column($browser->viewData('contents')['files'], 'path'))->toBe(['media/b.jpg']);
        $browser->call('firstListingPage')
            ->set('newFolderName', 'uploads')
            ->call('createFolder')
            ->assertHasNoErrors()
            ->call('navigateToFolder', 'uploads')
            ->set('upload', [UploadedFile::fake()->image('photo.jpg')])
            ->assertHasNoErrors()
            // media-upload adds the profile's date folder below the open folder.
            ->assertSet('currentPath', 'media/uploads/'.date('Y/m'));

        $upload = $disk->files('media/uploads/'.date('Y/m'))[0];
        expect($writes['fixtures/media/uploads/'] ?? null)->toBeFalse()
            ->and($writes['fixtures/'.$upload] ?? null)->toBeFalse();

        $browser->call('selectFile', $upload)
            ->assertDispatched('media-selected', fn (string $event, array $params) => $params['url'] === 'media://media-test-s3/'.$upload)
            ->assertSet('isOpen', false);
        $browser->dispatch('open-media-browser')
            ->call('deleteFolderByPath', 'media/uploads')
            ->assertHasErrors('media');
        expect($disk->fileExists($upload))->toBeTrue();

        $browser->call('deleteFile', 'media/b.jpg')
            ->call('deleteFile', $upload)
            ->call('deleteFolderByPath', 'media/uploads')
            ->assertHasNoErrors();
        expect($disk->fileExists('media/b.jpg'))->toBeFalse()
            ->and($disk->directoryExists('media/uploads'))->toBeFalse();
    } finally {
        $client->deleteMatchingObjects($bucket, 'fixtures/');
        $client->deleteBucket(['Bucket' => $bucket]);
    }
});
