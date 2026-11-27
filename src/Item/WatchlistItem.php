<?php

namespace HeimrichHannot\WatchlistBundle\Item;

use Contao\CoreBundle\Filesystem\FilesystemItem;
use Contao\CoreBundle\Filesystem\VirtualFilesystemInterface;
use Contao\CoreBundle\Image\Studio\Figure;
use Contao\CoreBundle\Image\Studio\Studio;
use Contao\Image;
use Contao\Image\PictureConfiguration;
use Contao\System;
use HeimrichHannot\WatchlistBundle\Model\WatchlistConfigModel;
use HeimrichHannot\WatchlistBundle\Model\WatchlistItemModel;
use HeimrichHannot\WatchlistBundle\Model\WatchlistModel;
use Symfony\Component\Uid\Uuid;

class WatchlistItem
{
    private readonly WatchlistItemType $type;
    private ?FilesystemItem $file;
    private ?WatchlistConfigModel $config;
    private string $downloadUrl;

    /**
     * @internal Use factory to create new instances
     */
    public function __construct(
        private readonly WatchlistItemModel $model,
        private readonly VirtualFilesystemInterface $filesystem,
        private readonly Studio $studio,
        private readonly \Closure $downloadUrlCallback,
    ) {
        $this->type = WatchlistItemType::from($this->model->type ?? WatchlistItemType::FILE->value);
    }

    public function getType(): WatchlistItemType
    {
        return $this->type;
    }

    public function fileExist(): bool
    {
        $this->resolveFile();

        return null !== $this->file;
    }

    public function getPath(): ?string
    {
        $this->resolveFile();

        return $this->file?->getPath();
    }

    public function getModel(): ?WatchlistItemModel
    {
        return $this->model;
    }

    public function applyToTemplateData(array $data): array
    {
        return match ($this->type) {
            WatchlistItemType::FILE => $this->fileTemplateData($data),
            WatchlistItemType::ENTITY => $this->entityTemplateData($data),
        };
    }

    public function getTitle(): string
    {
        if ($this->model->title) {
            return $this->model->title;
        }

        return $this->getFile()?->getName() ?: '';
    }

    public function getImage(PictureConfiguration|array|int|string|null $size = null): ?Figure
    {
        $this->resolveFile();
        if (!$this->fileExist()) {
            return null;
        }

        $figureBuilder = $this->studio->createFigureBuilder()
            ->fromUuid($this->file->getUuid())
            ->enableLightbox();

        if ($size) {
            $figureBuilder->setSize($size);
        } elseif ($this->getConfig()?->imgSize) {
            $figureBuilder->setSize($this->getConfig()->imgSize);
        }

        return $figureBuilder->buildIfResourceExists();
    }

    public function getFile(): ?FilesystemItem
    {
        $this->resolveFile();

        return $this->file;
    }

    public function getDownloadUrl(): string
    {
        if (!isset($this->downloadUrl)) {
            $this->downloadUrl = ($this->downloadUrlCallback)($this);
        }

        return $this->downloadUrl;
    }

    public function getFileSize(bool $readable = true): string
    {
        if (!$this->getFile()) {
            return '';
        }

        return System::getReadableSize($this->file->getFileSize());
    }

    public function getUrl(): string
    {
        if (WatchlistItemType::ENTITY === $this->type) {
            return $this->model->entityUrl ?? '';
        }

        return $this->getDownloadUrl();
    }

    public function isFile(): bool
    {
        return WatchlistItemType::FILE === $this->type;
    }

    public function isEntity(): bool
    {
        return WatchlistItemType::ENTITY === $this->type;
    }

    private function resolveFile(): void
    {
        if (isset($this->file)) {
            return;
        }

        $uuid = match ($this->type) {
            WatchlistItemType::FILE => $this->model->file,
            WatchlistItemType::ENTITY => $this->model->entityFile,
        };

        // An entity without a file (or a broken reference) has no file - not an exception
        try {
            $this->file = $uuid ? $this->filesystem->get(Uuid::fromString($uuid)) : null;
        } catch (\InvalidArgumentException) {
            $this->file = null;
        }
    }

    private function getConfig(): ?WatchlistConfigModel
    {
        if (isset($this->config)) {
            return $this->config;
        }

        $watchlist = WatchlistModel::findByPk($this->model->pid);
        if (!$watchlist) {
            $this->config = null;

            return $this->config;
        }
        $this->config = WatchlistConfigModel::findByPk($watchlist->config);

        return $this->config;
    }

    private function fileTemplateData(array $data): array
    {
        if (!$this->fileExist()) {
            $data['existing'] = false;
            $data['fileItem'] = null;
            $data['file'] = '';

            return $data;
        }

        $data['existing'] = true;
        $data['fileItem'] = $this->file;
        $data['file'] = (string) $this->file->getUuid();
        $data['downloadUrl'] = $this->getDownloadUrl();

        if (empty($data['title'])) {
            $data['title'] = $this->getTitle();
        }

        $data['filesize'] = System::getReadableSize($this->file->getFileSize());
        $data['icon'] = Image::getPath($GLOBALS['TL_MIME'][$this->file->getExtension(true)][1]);
        $data['hash'] = md5(implode('_', array_filter([$this->getType()->value, $this->model->pid, $this->model->file])));
        $data['figure'] = $this->getImage();

        return $data;
    }

    private function entityTemplateData(array $data): array
    {
        $data['entityTable'] = $this->model->entityTable;
        $data['entity'] = $this->model->entity;
        $data['entityUrl'] = $this->model->entityUrl;
        $data['entityFile'] = (string) $this->getFile()?->getUuid() ?: '';
        $data['existing'] = $this->fileExist();
        $data['hash'] = md5(implode('_', [$this->getType()->value, $this->model->pid, $this->model->entityTable, $this->model->entity]));
        $data['figure'] = $this->getImage();

        return $data;
    }
}
