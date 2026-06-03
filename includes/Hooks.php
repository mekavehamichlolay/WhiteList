<?php

namespace MediaWiki\Extension\WhiteList;

use MediaWiki\Config\Config;
use MediaWiki\Hook\BeforeParserFetchTemplateRevisionRecordHook;
use MediaWiki\Hook\PageMoveCompleteHook;
use MediaWiki\Hook\RecentChange_saveHook;
use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;
use MediaWiki\Linker\LinkTarget;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\Hook\PageDeleteCompleteHook;
use MediaWiki\Page\ProperPageIdentity;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\Hook\GetUserPermissionsErrorsHook;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Status\Status;
use MediaWiki\Storage\Hook\PageSaveCompleteHook;
use MediaWiki\Title\Title;
use RequestContext;

class Hooks implements 
    GetUserPermissionsErrorsHook, 
    PageMoveCompleteHook, 
    PageDeleteCompleteHook, 
    BeforeParserFetchTemplateRevisionRecordHook, 
    PageSaveCompleteHook, 
    LoadExtensionSchemaUpdatesHook,
    RecentChange_saveHook
{
    
    private array $wlNs = [];
    private array $blNs = [];
    private Config $config;
    private const FULL_MODE = 'full';
    private string $mode = self::FULL_MODE;

    public function __construct( Config $config ) {
        $this->config = $config;
        $this->wlNs = $this->config->get( 'WhiteListNamespaces' ) ?? [];
        $this->blNs = $this->config->get( 'WhiteListBlackNamespaces' ) ?? [];
        $this->mode = $this->config->get( 'WhiteListMode' ) ?? self::FULL_MODE;
    }

    /**
     * @inheritDoc
     */
    public function onGetUserPermissionsErrors( $title, $user, $action, &$result ) {
        if ( $this->mode === self::FULL_MODE ) {
            return;
        }
        if ( $title->isSpecialPage() ){
            return;
        }
        if ( !$title || !$title->canExist() || $title->getId() <= 0 ) {
            return;
        }
        $main = new Main( $title );
        if ( $main->isShowed() ) { 
            return;
        }
        $result[] = [ 'whitelist-denied', 'read' ];
        $context = RequestContext::getMain();
        $req = $context->getRequest();
        $req->getSession()->set( 'whitelist_original_title', $title->getPrefixedText() );
        return false;
    }

    /**
     * @inheritDoc
     */
    public function onPageMoveComplete( $old, $new, $user, $pageid, $redirid,
		$reason, $revision
	) {
        if ( $old->getNamespace() === $new->getNamespace() ) {
            return;
        }
        $oldNs = $old->getNamespace();
        $newNs = $new->getNamespace();
        $notReleventNS = array_merge( $this->wlNs, $this->blNs );
        if ( in_array( $oldNs, $notReleventNS ) && in_array( $newNs, $notReleventNS ) ) {
            return;
        }
         if ( in_array( $oldNs, $this->wlNs ) && !in_array( $newNs, $notReleventNS ) && $this->mode !== self::FULL_MODE ) {
            $main = new Main( $new );
            $status = Status::newGood();
            $main->addToWhiteList( $status );
        } elseif ( !in_array( $oldNs, $notReleventNS ) && in_array( $newNs, $notReleventNS ) ) {
            $main = new Main( $old );
            $status = Status::newGood();
            $main->deletefromWhiteList( $status, null );
        }        
    }

    /**
     * @inheritDoc
     */
    public function onPageDeleteComplete(
		ProperPageIdentity $page,
		Authority $deleter,
		string $reason,
		int $pageID,
		RevisionRecord $deletedRev,
		ManualLogEntry $logEntry,
		int $archivedRevisionCount
	) {
        $main = new Main( Title::newFromID( $pageID ) );
        $status = Status::newGood();
        $main->deletefromWhiteList( $status );
    }

    public function onBeforeParserFetchTemplateRevisionRecord(
		?LinkTarget $contextTitle, LinkTarget $title,
		bool &$skip, ?RevisionRecord &$revRecord
	) {
        $main = new Main( Title::newFromLinkTarget( $title ) );
        if ( $main->isShowed() ) {
            return;
        }
        $skip = true;
        return false;
    }

    /**
     * @inheritDoc
     * make sure all new pages created in the whitelisted site are automaticly added to the whitelist
     */
    public function onPageSaveComplete(
		$wikiPage,
		$user,
		$summary,
		$flags,
		$revisionRecord,
		$editResult
	) {
        if ( $this->mode !== self::FULL_MODE ) {
            $notReleventNS = array_merge( $this->wlNs, $this->blNs );
            if ( in_array( $wikiPage->getTitle()->getNamespace(), $notReleventNS ) ) {
                return;
            }
            if ( ( $flags & EDIT_NEW ) === 0 ) {
                return;
            }
            $main = new Main( $wikiPage->getTitle() );
            $status = Status::newGood();
            $main->addToWhiteList( $status );
            
        }
    }

    /**
     * @inheritDoc
     * add tag to changes from not the main site
     */
    public function onRecentChange_save( $recentChange ) {
        if ( $this->mode !== self::FULL_MODE ) {
            $recentChange->addTags( 'whitelist-edited' . $this->mode );
        }
    }

    public function onLoadExtensionSchemaUpdates( $updater ) {
        $type = $updater->getDB()->getType();
        $updater->addExtensionTable(
            'whitelist',
            __DIR__ . '/../dataBase/' . $type . '/tables-generated.sql'
        );
    }
}