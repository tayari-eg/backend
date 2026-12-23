<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\FileAdder;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * For models with InteractsWithMedia whose files must survive a rolled back delete, and not outlive a committed one.
 */
trait OwnsDocuments
{
    /**
     * @throws ModelNotFoundException when this model was deleted while the file was stored; the file is removed
     */
    public function addDocument(UploadedFile $file, string $collection): Media
    {
        // Remembers the media, because its row may already be gone when Media Library fails.
        $fileAdder = new class(app(Filesystem::class)) extends FileAdder
        {
            public ?Media $attached = null;

            protected function processMediaItem(HasMedia $model, Media $media, FileAdder $fileAdder): void
            {
                $this->attached = $media;

                parent::processMediaItem($model, $media, $fileAdder);
            }
        };

        try {
            return $fileAdder->setSubject($this)->setFile($file)->toMediaCollection($collection);
        } catch (Throwable $exception) {
            // Media Library reads the model again for a single-file collection, and breaks when it is gone.
            if (static::query()->whereKey($this->getKey())->exists()) {
                throw $exception;
            }

            $this->media()->get()->each(fn (Media $media) => $media->delete());
            $fileAdder->attached?->delete();

            throw (new ModelNotFoundException)->setModel(static::class, [$this->getKey()]);
        }
    }

    /**
     * Deletes the model and its media rows now, and the files only once the outermost transaction has committed. The
     * model's own delete() removes the files at once, and a rollback can't bring them back.
     */
    public function deleteWithFilesAfterCommit(): void
    {
        // A locking read, so a document uploaded after this transaction's snapshot is not missed.
        $media = $this->media()->lockForUpdate()->get();

        // A bulk delete: the deleted event of a media row would remove its files.
        $this->media()->whereKey($media->modelKeys())->delete();
        $this->deletePreservingMedia();

        DB::afterCommit(fn () => $media->each(fn (Media $file) => rescue(fn () => self::removeFiles($file))));
    }

    private static function removeFiles(Media $media): void
    {
        app(Filesystem::class)->removeAllFiles($media);

        // The disks don't throw, so a file that could not be deleted is only noticed here.
        if (Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
            throw new RuntimeException("The file of deleted media {$media->id} could not be removed.");
        }
    }
}
