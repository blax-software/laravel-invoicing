<?php

namespace Blax\Invoicing\Tests\Fixtures;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter as Adapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Mockery;

/**
 * A disk as an app sees remote storage: files can be read and written, but
 * path() is no file on this machine and the driver has no URLs.
 */
class RemoteDisk
{
    public static function register(string $name): void
    {
        Storage::extend('test-remote', fn ($app, array $config) => new FilesystemAdapter(
            new Filesystem(new LocalFilesystemAdapter($config['bytes_in'])),
            Mockery::mock(Adapter::class),
        ));

        config()->set("filesystems.disks.{$name}", [
            'driver' => 'test-remote',
            'bytes_in' => config('filesystems.disks.local.root').'/'.$name,
        ]);
    }
}
