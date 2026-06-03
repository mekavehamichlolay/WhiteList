<?php

namespace MediaWiki\Extension\WhiteList\Specials;

use MediaWiki\SpecialPage\SpecialPage;

class SpecialMannageWhiteList extends SpecialPage {
    public function __construct() {
        parent::__construct( 'MannageWhiteList', 'managnewhitelist' );
    }

    /**
     * @inheritDoc
     */
    public function execute( $sub ) {
        $this->setHeaders();
        $out = $this->getOutput();
        $out->setPageTitle( $this->msg( 'managnewhitelist' ) );
    }
}