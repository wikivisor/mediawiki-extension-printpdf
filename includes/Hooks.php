<?php

namespace MediaWiki\Extension\PrintPdf;

use MediaWiki\Hook\SkinTemplateNavigation__UniversalHook;

class Hooks implements SkinTemplateNavigation__UniversalHook {

	/**
	 * Add the PDF action to the page actions of existing pages, for users who may use it.
	 * Not on old revisions: the action prints the current one.
	 *
	 * @inheritDoc
	 */
	public function onSkinTemplateNavigation__Universal( $sktemplate, &$links ): void {
		$title = $sktemplate->getRelevantTitle();
		if ( !$title || !$title->exists() || $sktemplate->getRequest()->getCheck( 'oldid' )
			|| !$sktemplate->getAuthority()->isAllowed( 'printpdf' )
		) {
			return;
		}
		$links['actions']['printpdf'] = [
			'class' => $sktemplate->getRequest()->getRawVal( 'action' ) === 'printpdf' ? 'selected' : false,
			'text' => $sktemplate->msg( 'printpdf-action' )->text(),
			'href' => $title->getLocalURL( [ 'action' => 'printpdf' ] ),
		];
	}
}
