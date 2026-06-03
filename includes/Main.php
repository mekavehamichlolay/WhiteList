<?php

namespace MediaWiki\Extension\WhiteList;

use InvalidArgumentException;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\PermissionStatus;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use RuntimeException;
use StatusValue;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\ILoadBalancer;

class Main {
    /** store constants for table and column names */
    private const TABLE_NAME = 'wl_title';
    private const COLUMN_ID = 'wl_id';
    private const COLUMN_TITLE_ID = 'wl_title_id';
    private const CACHE_PREFIX = 'wl_title_';
    private const CACHE_TTL = 3600 * 24 * 30; // 30 days

    public const PERMISSION = 'whitelist-manage';
    public const LOG_NAME = 'whitelist';

    /** class variables */
    private  Title $title;
    private WANObjectCache $cache;
    private ILoadBalancer $lb;

    private string $mode = 'full';
    private array $availableModes = [ 'full', 'wl' ];
    private array $whiteListedNamespaces = [ ];
    private array $blackListedNamespaces = [ ];

    /**
     * @param Title $title The title object for the page to be whitelisted
     */
    public function __construct( Title $title ) {
        if ( !$title || !($title instanceof Title) || $title->getId() <= 0 ) {
            throw new InvalidArgumentException('Invalid title provided');
        }
        $this->title = $title;
        $this->cache = MediaWikiServices::getInstance()->getMainWANObjectCache();
        $this->lb = MediaWikiServices::getInstance()->getDBLoadBalancer();
        $this->setMode();
    }

    public function getMode(): string {
        return $this->mode;
    }

    private function setMode(): void {
        $config = MediaWikiServices::getInstance()->getMainConfig();
        $mode = $config->get( 'WhiteListMode' );
        if ( in_array( $mode, $this->availableModes ) ) {
            $this->mode = $mode;
        } else {
            $this->mode = 'full';
        }
        if ( $this->mode !== 'full' ) {
            if ( is_array( $config->get( 'WhiteListNamespaces' ) ) ) {
                $this->whiteListedNamespaces = $config->get( 'WhiteListNamespaces' );
            } else {
                $this->whiteListedNamespaces = [ (int)$config->get( 'WhiteListNamespaces' ) ];
            }
            if ( is_array( $config->get( 'WhiteListBlackNamespaces' ) ) ) {
                $this->blackListedNamespaces = $config->get( 'WhiteListBlackNamespaces' );
            } else {
                $this->blackListedNamespaces = [ (int)$config->get( 'WhiteListBlackNamespaces' ) ];
            }
        }
    }
    private function getCacheKey(): string {
        return self::CACHE_PREFIX . $this->title->getId();
    }

    private function invalidateCache(): void {
        $this->cache->delete( $this->getCacheKey() );
    }

    private function showFromCache(): bool {
        return (bool)$this->getWLID( false, true );
    }

    private function showFromDatabase(): bool {
        return (bool)$this->getWLID( false, false );
    }

    private function getWLID( bool $forEdit, bool $useCache = false ): false|int {
        if ( $useCache ) {
            $cacheKey = $this->getCacheKey();
            return (int)$this->cache->getWithSetCallback(
                $cacheKey,
                self::CACHE_TTL,
                function () use ( $forEdit ) {
                    return $this->getWLID( $forEdit, false ) || 0;
                }
            ) || false;
        }
        $dbr = $this->lb->getConnection( $forEdit ? DB_PRIMARY : DB_REPLICA );
        $row = $dbr->newSelectQueryBuilder()
            ->select( self::COLUMN_ID )
            ->from( self::TABLE_NAME )
            ->where( [ self::COLUMN_TITLE_ID => $this->title->getId() ] )
            ->caller(__METHOD__)
            ->fetchRow();
        return $row ? (int)$row->{ self::COLUMN_ID } : false;
    }

    public function isShowed(): bool {
        if ( $this->mode === 'full' ) {
            return true;
        }
        if ( in_array( $this->title->getNamespace(), $this->blackListedNamespaces ) ) {
            return false;
        }
        if ( in_array( $this->title->getNamespace(), $this->whiteListedNamespaces ) ) {
            return true;
        }
        return $this->showFromCache(); 
    }

    public static function changeWhiteListStatus( Title $title, bool $show, User $authority, bool $publish = true ): StatusValue {
        if ( !$title || !($title instanceof Title) || $title->getId() <= 0 ) {
            throw new InvalidArgumentException('Invalid title provided');
        }
        if ( !$authority->authorizeAction( self::PERMISSION ) ) {
            return PermissionStatus::newFatal('permissiondenied', [ self::PERMISSION ] );
        }
        $main = new self( $title );
        $current = $main->getWLID( true, false );
        $status = Status::newGood();
        if ( $show ) {
            $main->addToWhiteList( $status, $current );
             if ( !$status->isOK() ) {
                return $status;
            }

        } else {
            $main->deletefromWhiteList( $status, $current );
             if ( !$status->isOK() ) {
                return $status;
            }
        }
        
        $logId = $main->publishLogEntry( $authority, $show, $current, $publish );
        return Status::newGood( $logId );
    }

    public function addToWhiteList( StatusValue &$status, ?int &$current = null ): StatusValue {
        $current = $current ?? $this->getWLID( true, false );
        if ( $current !== false ) {
            return $status->merge( Status::newGood( 'whitelist-already-shown' ) );
        }
        $dbw = $this->lb->getConnection( DB_PRIMARY );
        $dbw->insert(
            self::TABLE_NAME,
            [ self::COLUMN_TITLE_ID => $this->title->getId() ],
            __METHOD__
        );
        if ( $dbw->affectedRows() !== 1 ) {
            throw new RuntimeException('Failed to insert whitelist entry into database');
        }
        $current = $dbw->insertId();
        $this->invalidateCache();
        return $status->merge( Status::newGood( 'whitelist-shown' ) );
    }

    public function deletefromWhiteList( StatusValue &$status, ?int $id = null ): StatusValue {
        $current = $id ?? $this->getWLID( true, false );
        if ( $current === false ) {
            return $status->merge( Status::newGood( 'whitelist-already-hidden' ) );
        }
        if ( $current < 1) {
            return $status->merge( Status::newFatal( 'whitelist-invalid-id' ) );
        }
        $dbw = $this->lb->getConnection( DB_PRIMARY );
        $dbw->delete(
            self::TABLE_NAME,
            [ self::COLUMN_ID => $current ],
            __METHOD__
        );
        if ( $dbw->affectedRows() !== 1 ) {
            throw new RuntimeException('Failed to delete whitelist entry from database');
        }
        $this->invalidateCache();
        return $status->merge( Status::newGood( 'whitelist-hidden' ) );
    }

    private function publishLogEntry( User $user, bool $show, int $id, ?bool $publish = true ): int {
        $action = $show ? 'whitelist-add' : 'whitelist-remove';
        $logEntry = new ManualLogEntry( self::LOG_NAME, $action );
        $logEntry->setPerformer( $user );
        $logEntry->setTarget( $this->title );
        if ( is_int($id) ) {
            $logEntry->setRelations( [ self::COLUMN_ID => $id, self::COLUMN_TITLE_ID => $this->title->getId() ] );
        }
        $id = $logEntry->insert();
        if ( $publish ) {
            $logEntry->publish( $id );
        }
        return $id;
    }

}