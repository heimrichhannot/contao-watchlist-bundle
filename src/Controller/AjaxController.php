<?php

/*
 * Copyright (c) 2023 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\WatchlistBundle\Controller;

use Contao\CoreBundle\Controller\AbstractController;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Database;
use Contao\FilesModel;
use Contao\FrontendTemplate;
use Contao\PageModel;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use HeimrichHannot\UtilsBundle\Util\Utils;
use HeimrichHannot\WatchlistBundle\DataContainer\WatchlistItemContainer;
use HeimrichHannot\WatchlistBundle\Item\WatchlistItemFactory;
use HeimrichHannot\WatchlistBundle\Item\WatchlistItemType;
use HeimrichHannot\WatchlistBundle\Model\WatchlistModel;
use HeimrichHannot\WatchlistBundle\Util\WatchlistUtil;
use HeimrichHannot\WatchlistBundle\Watchlist\WatchlistContentFactory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(defaults: ['_scope' => 'frontend'])]
class AjaxController extends AbstractController
{
    const WATCHLIST_URI = '/_huh_watchlist';
    const WATCHLIST_DOWNLOAD_ALL_URI = '/_huh_watchlist/download_all';
    const WATCHLIST_CONTENT_URI = '/_huh_watchlist/content';
    const WATCHLIST_ITEM_URI = '/_huh_watchlist/item';

    public function __construct(
        private readonly ContaoFramework         $framework,
        private readonly WatchlistUtil           $watchlistUtil,
        private readonly Utils                   $utils,
        private readonly string                  $projectDir,
        private readonly TranslatorInterface     $translator,
        private readonly Connection              $connection,
        private readonly WatchlistItemFactory    $watchlistItemFactory,
        private readonly WatchlistContentFactory $watchlistContentFactory,
    ) {}

    #[Route('/_huh_watchlist/content', name: 'huh_watchlist_content')]
    public function watchlistContentAction(Request $request): Response
    {
        $this->framework->initialize();

        switch ($request->getMethod()) {
            case Request::METHOD_GET:
                $rootPage = $request->get('wl_root_page');
                $page = null;

                if ($rootPage && !$request->attributes->has('pageModel')) {
                    $page = PageModel::findByPk((int)$rootPage);

                    if ($page && $page->id == $rootPage) {
                        // needed to fix warning in contao:
                        if (!$page->trail) {
                            $page->trail = [];
                        }

                        // add page model to request and global to make it available in dependent code
                        $request->attributes->set('pageModel', $page);

                        if (!isset($GLOBALS['objPage'])) {
                            $GLOBALS['objPage'] = $page;
                        }
                    }
                }

                $config = $this->watchlistUtil->getCurrentWatchlistConfig($rootPage);

                if (null === $config) {
                    return new Response('No watchlist config found. Please set it in your page root.', 500);
                }

                $watchlist = $this->watchlistUtil->getCurrentWatchlist([
                    'rootPage' => $rootPage,
                ]);

                return new Response(
                    (string)$this->watchlistContentFactory->build(
                        $watchlist ?: $config,
                        $page
                    )
                );

            default:
                return new Response('Method not allowed', 405);
        }
    }

    #[Route("/_huh_watchlist", name: "huh_watchlist", methods: ["DELETE"])]
    public function watchlistAction(Request $request): Response
    {
        $this->framework->initialize();

        $rootPage = $request->get('wl_root_page');

        switch ($request->getMethod()) {
            case Request::METHOD_DELETE:
                $watchlist = $this->watchlistUtil->getCurrentWatchlist([
                    'rootPage' => $rootPage,
                ]);

                if (null === $watchlist) {
                    return new Response('No watchlist found.', 500);
                }

                $this->connection->delete('tl_watchlist_item', ['pid' => $watchlist->id]);
                $watchlist->delete();

                return new Response('Watchlist deleted successfully.');

            default:
                return new Response('Method not allowed', 405);
        }
    }

    #[Route("/_huh_watchlist/download_all", name: "huh_watchlist_downlad_all", methods: ["GET"])]
    public function watchlistDownloadAllAction(Request $request): Response
    {
        $this->framework->initialize();

        $watchlist = null;

        // A shared list is addressed by its uuid, as on its share page - not by its numeric id, which anybody could
        // count up to download other members' lists
        if ($uuid = (string) $request->query->get('watchlist')) {
            $watchlist = WatchlistModel::findByUuid($uuid);
        }

        if (!$watchlist && $request->query->has('wl_root_page')) {
            $rootPageId = (int)$request->query->get('wl_root_page');
            $watchlist = $this->watchlistUtil->getCurrentWatchlist([
                'rootPage' => $rootPageId,
            ]);
        }

        if (null === $watchlist) {
            return new Response('A watchlist couldn\'t be created or found.', 404);
        }

        // Every item with a file: files and entities that carry one (a media library entry's image) - the same items
        // that make the list offer this download. Before, entities were left out and the download was empty.
        $files = [];

        foreach ($this->watchlistUtil->getWatchlistItems($watchlist->id) as $item) {
            $wlItem = $this->watchlistItemFactory->build($item);

            if (!$wlItem->fileExist()) {
                continue;
            }

            $path = $this->projectDir . '/files/' . $wlItem->getPath();

            if (is_file($path)) {
                $files[] = $path;
            }
        }

        $files = array_values(array_unique($files));

        if (!$files) {
            return new Response('The watchlist contains no downloadable files.', 404);
        }

        $cacheDir = sys_get_temp_dir() . '/huh_watchlist';

        $fileSystem = new Filesystem();

        if (!$fileSystem->exists($cacheDir)) {
            $fileSystem->mkdir($cacheDir);
        }

        $hash = md5($watchlist->id . ' ' . implode(',', array_map(static fn (string $file): string => $file . ':' . filemtime($file), $files)));
        $fileName = 'watchlist_' . $hash . '.zip';
        $filePath = $cacheDir . \DIRECTORY_SEPARATOR . $fileName;

        if (!$fileSystem->exists($filePath)) {
            // Built under a temporary name, so a broken or concurrent build never leaves a half archive in the cache
            $tmpPath = $filePath . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $zip = new \ZipArchive();

            if (true !== $zip->open($tmpPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
                throw new \RuntimeException(sprintf('Failed to create zip archive at "%s".', $tmpPath));
            }

            $names = [];

            foreach ($files as $file) {
                // Same file name in two folders: number the second one instead of overwriting the first
                $name = basename($file);

                for ($i = 2; isset($names[$name]); ++$i) {
                    $name = pathinfo($file, \PATHINFO_FILENAME) . '-' . $i . ('' !== ($ext = pathinfo($file, \PATHINFO_EXTENSION)) ? '.' . $ext : '');
                }

                $names[$name] = true;

                if (!$zip->addFile($file, $name)) {
                    throw new \RuntimeException(sprintf('Failed to add file "%s" to the zip archive.', $file));
                }
            }

            if (!$zip->close()) {
                throw new \RuntimeException(sprintf('Failed to write the zip archive at "%s".', $tmpPath));
            }

            $fileSystem->rename($tmpPath, $filePath, true);
        }

        // Streamed from disk: a list of originals can be hundreds of megabytes
        $response = new BinaryFileResponse($filePath);
        $response->headers->set('Content-Type', 'application/zip');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'watchlist.zip');

        return $response;
    }

    #[Route("/_huh_watchlist/item", name: "huh_watchlist_item", methods: ["POST"])]
    public function watchlistItemAction(Request $request): Response
    {
        $this->framework->initialize();

        switch ($request->getMethod()) {
            case Request::METHOD_POST:
                // create/delete (couldn't use the DELETE method because it can't have a payload which is necessary to check whether a
                // DELETE is permitted in the current context)
                $data = json_decode($request->getContent(), true);
                $cleanedData = [];
                $rootPage = $data['rootPage'];
                $deleteMode = $data['delete'];

                // clean user input (avoid injection)
                $db = Database::getInstance();

                foreach ($data as $field => $value) {
                    if (!$db->fieldExists($field, 'tl_watchlist_item')) {
                        continue;
                    }

                    $cleanedData[$field] = $value;
                }

                $data = $cleanedData;

                // get or create watchlist
                if (!empty($data['pid'])) {
                    $watchlist = WatchlistModel::findByUuid($data['pid']);
                } else {
                    $watchlist = $this->watchlistUtil->getCurrentWatchlist([
                        'rootPage' => $rootPage,
                        'createIfNotExisting' => true,
                    ]);
                }

                // watchlist creation failed
                if (null === $watchlist) {
                    return new Response('A watchlist couldn\'t be created or found.', 500);
                }

                $data['pid'] = $watchlist->id;

                if (isset($data['file'])) {
                    $data['file'] = StringUtil::uuidToBin($data['file']);
                }

                if ($deleteMode) {
                    if (null === ($item = $this->watchlistUtil->getWatchlistItemByData($data, $watchlist->id))) {
                        return new Response('Watchlist item with the given id couldn\'t be found.', 404);
                    }

                    $result = $item->delete();


                    if ($result > 0) {
                        $watchlist->tstamp = time();
                        $watchlist->save();
                        return new Response('Watchlist item deleted successfully.');
                    }

                    return new Response('Error deleting watchlist item.', 500);
                }

                // create mode
                // already existing?
                if (null !== $this->watchlistUtil->getWatchlistItemByData($data, $watchlist->id)) {
                    return new Response(
                        $this->translator->trans('MSC.watchlistBundle.itemAlreadyInCurrentWatchlist', [], 'contao_default'),
                        409
                    );
                }

                switch ($data['type']) {
                    case WatchlistItemContainer::TYPE_FILE:
                        $fileModel = FilesModel::findByUuid($data['file']);

                        if (null === $fileModel) {
                            return new Response('File with the given uuid couldn\'t be found.', 404);
                        }

                        // get title from file
                        if (!isset($data['title'])) {
                            // filename is the fallback
                            $data['title'] = $fileModel->name;

                            // translate
                            $meta = StringUtil::deserialize($fileModel->meta, true);

                            if (isset($meta[$GLOBALS['TL_LANGUAGE']]['title'])) {
                                $data['title'] = $meta[$GLOBALS['TL_LANGUAGE']]['title'];
                            }
                        }

                        $result = $this->watchlistUtil->addItemToWatchlist(
                            $data, $watchlist
                        );

                        if (null === $result) {
                            return new Response('Error while adding the item to watchlist.');
                        }

                        return new Response('Item successfully added.');

                    case WatchlistItemContainer::TYPE_ENTITY:
                        if (null === $this->utils->model()->findModelInstanceByPk($data['entityTable'], $data['entity'])) {
                            return new Response('Entity with the given id couldn\'t be found in the given table.', 404);
                        }

                        if (isset($data['entityFile'])) {
                            $data['entityFile'] = StringUtil::uuidToBin($data['entityFile']);
                        }

                        $result = $this->watchlistUtil->addItemToWatchlist(
                            $data, $watchlist
                        );

                        if (null === $result) {
                            return new Response('Error while adding the item to watchlist.');
                        }

                        return new Response('Item successfully added.');
                }

                return new Response('Watchlist item type unsupported.', 500);

            default:
                return new Response('Method not allowed', 405);
        }
    }
}
