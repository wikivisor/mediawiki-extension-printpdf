<?php

namespace MediaWiki\Extension\PrintPdf;

use MediaWiki\Actions\Action;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\Html\Html;
use MediaWiki\Language\Language;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Output\OutputPage;
use MediaWiki\Page\Article;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Request\FauxRequest;
use MediaWiki\ResourceLoader\Context as ResourceLoaderContext;
use MediaWiki\ResourceLoader\ResourceLoader;
use MediaWiki\ResourceLoader\SkinModule;
use MediaWiki\Shell\CommandFactory;
use MediaWiki\Skin\SkinFactory;
use MediaWiki\Utils\UrlUtils;
use RuntimeException;

/**
 * action=printpdf: print the page to PDF with Chromium.
 *
 * The page is rendered as a self-contained HTML document: the parsed content, the skin's,
 * the content's and the site's style modules (MediaWiki:Common.css, MediaWiki:Print.css),
 * and images read from the upload directory. Chromium prints it with print media, so the
 * wiki's print styles, @page rules included, decide the layout.
 */
class PrintPdfAction extends Action {

	/** Seconds Chromium may take for one page */
	private const TIMEOUT = 120;

	/** Seconds a request waits for a free render slot before answering 503 */
	private const SLOT_WAIT = 30;

	public function __construct(
		Article $article,
		IContextSource $context,
		private readonly CommandFactory $commandFactory,
		private readonly ResourceLoader $resourceLoader,
		private readonly SkinFactory $skinFactory,
		private readonly UrlUtils $urlUtils,
		private readonly Language $contentLanguage
	) {
		parent::__construct( $article, $context );
	}

	/** @inheritDoc */
	public function getName() {
		return 'printpdf';
	}

	/** @inheritDoc */
	public function getRestriction() {
		return 'printpdf';
	}

	/** @inheritDoc */
	public function requiresWrite() {
		return false;
	}

	/** @inheritDoc */
	public function requiresUnblock() {
		return false;
	}

	/** @inheritDoc */
	public function show() {
		$config = $this->getContext()->getConfig();
		$chromePath = $config->get( 'PrintPdfChromePath' );
		// Resolved once, for the cache key and the command alike: the `current` link may move
		$chrome = realpath( $chromePath );
		if ( $chrome === false || !is_file( $chrome ) || !is_executable( $chrome ) ) {
			$this->showError( 500, 'printpdf-error-chrome-missing', $chromePath );
			return;
		}
		$page = $this->getWikiPage();
		$parserOutput = $page->exists() ? $page->getParserOutput( ParserOptions::newFromAnon() ) : false;
		if ( !$parserOutput ) {
			$this->showError( 404, 'printpdf-error-nopage' );
			return;
		}

		// bin/render runs Chromium in its own temporary directory: HTML in, PDF out. With
		// $wgPrintPdfRunAs it runs through sudo as that user, who can't read the wiki's secrets.
		$render = [ dirname( __DIR__ ) . '/bin/render', $chrome ];
		$runAs = $config->get( 'PrintPdfRunAs' );
		if ( $runAs !== null ) {
			$render = [ '/usr/bin/sudo', '-n', '-u', $runAs, '--', ...$render ];
		}
		$wikiHost = parse_url( $config->get( MainConfigNames::CanonicalServer ), PHP_URL_HOST );
		$flags = [
			'--headless',
			// Ubuntu's AppArmor blocks Chromium's own sandbox for unprivileged users;
			// the document is built here, from the wiki's own content.
			'--no-sandbox',
			'--disable-gpu',
			'--no-pdf-header-footer',
			// Network only to the wiki itself: every other host, loopback included,
			// goes to a proxy that doesn't exist
			'--proxy-server=http://127.0.0.1:9',
			"--proxy-bypass-list=<-loopback>;$wikiHost",
			// Wait for network resources (CSS images, fonts) before printing
			'--virtual-time-budget=10000',
		];
		[ $document, $files ] = $this->buildDocument( $parserOutput );
		// Everything the PDF depends on: the document (content, CSS, source), the local files it
		// shows (a re-uploaded image keeps its URL), the renderer (Chromium's versioned
		// directory, the user it runs as) and Chromium's flags
		$key = hash( 'sha256', implode( "\0", [
			$document, self::filesFingerprint( $files ), ...$render, ...$flags,
		] ) );
		$cache = new PdfCache(
			$config->get( 'PrintPdfCacheDirectory' ) ?? $this->defaultCacheDirectory(),
			$config->get( 'PrintPdfMaxRenders' ),
			$config->get( 'PrintPdfCacheExpiryDays' )
		);
		$pageId = $page->getId();
		$revisionId = $page->getLatest();

		try {
			$cache->ensureTrusted();
			$pdf = $cache->open( $pageId, $revisionId, $key );
			if ( $pdf !== null ) {
				$this->sendPdf( $pdf, 'hit' );
				return;
			}
			// A ticket bounds the PHP workers rendering or waiting; requests for the page wait for
			// one render and then find it cached; a render slot bounds the Chromiums
			[ $state, $value ] = $cache->withTicket( fn () => $cache->withPageLock(
				$pageId,
				self::TIMEOUT + self::SLOT_WAIT,
				function () use ( $cache, $pageId, $revisionId, $key, $render, $flags, $document ) {
					$pdf = $cache->open( $pageId, $revisionId, $key );
					return $pdf !== null ? [ 'hit', $pdf ] : $cache->withRenderSlot(
						self::SLOT_WAIT,
						fn () => $this->render( $cache, $render, $flags, $document, $pageId, $revisionId, $key )
					);
				}
			) );
		} catch ( PdfCacheBusy ) {
			$this->getRequest()->response()->header( 'Retry-After: ' . self::SLOT_WAIT );
			$this->showError( 503, 'printpdf-error-busy' );
			return;
		} catch ( RuntimeException $e ) {
			LoggerFactory::getInstance( 'PrintPdf' )->error( 'Cache failure: {message}', [ 'message' => $e->getMessage() ] );
			$this->showError( 500, 'printpdf-error-cache' );
			return;
		}
		if ( $state === 'failed' ) {
			[ $exitCode, $output ] = $value;
			$this->showError( 500, 'printpdf-error-render', (string)$exitCode,
				$config->get( MainConfigNames::ShowExceptionDetails ) ? $output : null );
			return;
		}
		$this->sendPdf( $value, $state );
	}

	/**
	 * Path, size and modification time of each file.
	 *
	 * @param string[] $files
	 * @return string
	 */
	private static function filesFingerprint( array $files ): string {
		$fingerprint = [];
		foreach ( array_unique( $files ) as $file ) {
			$stat = @stat( $file );
			$fingerprint[] = $file . ':' . ( $stat ? $stat['size'] . ':' . $stat['mtime'] : '-' );
		}
		return implode( "\n", $fingerprint );
	}

	/**
	 * Render the document into the cache.
	 *
	 * @param PdfCache $cache
	 * @param string[] $render the renderer's command: [ sudo …, ] bin/render, Chromium
	 * @param string[] $flags Chromium's flags
	 * @param string $document
	 * @param int $pageId
	 * @param int $revisionId
	 * @param string $key
	 * @return array{string,mixed} [ 'miss', the published PDF opened for reading ] or
	 *  [ 'failed', [ exit code, output ] ]
	 */
	private function render(
		PdfCache $cache, array $render, array $flags, string $document, int $pageId, int $revisionId, string $key
	): array {
		// The PDF goes to a file of the PHP user's (the shell redirects as that user), not into
		// memory: image-heavy pages give PDFs of tens of megabytes
		$file = $cache->newTemporaryFile();
		if ( $file === null ) {
			return [ 'failed', [ '-', 'no temporary file in the cache directory' ] ];
		}
		try {
			$result = $this->commandFactory->create()
				->params( ...$render, ...$flags )
				->unsafeParams( '>', escapeshellarg( $file ) )
				->stdin( $document )
				// Chromium reserves far more virtual memory than it uses, so a memory limit
				// (ulimit -v) kills it; CPU time adds up over its processes. Only wall time counts.
				->limits( [ 'memory' => 0, 'time' => 0, 'filesize' => 0, 'walltime' => self::TIMEOUT ] )
				->execute();
			if ( $result->getExitCode() !== 0 || file_get_contents( $file, false, null, 0, 5 ) !== '%PDF-' ) {
				$output = substr( $result->getStderr(), -4000 );
				LoggerFactory::getInstance( 'PrintPdf' )->error(
					'Rendering failed for {title} with exit code {exitCode}: {output}',
					[
						'title' => $this->getTitle()->getPrefixedText(),
						'exitCode' => $result->getExitCode(),
						'output' => $output,
					]
				);
				return [ 'failed', [ $result->getExitCode(), $output ] ];
			}
			// Opened while the page's lock is held: no newer PDF of the page can replace it first
			$pdf = $cache->publish( $file, $pageId, $revisionId, $key )
				? $cache->open( $pageId, $revisionId, $key ) : null;
			return $pdf !== null ? [ 'miss', $pdf ] : [ 'failed', [ '-', 'the PDF could not be stored in the cache' ] ];
		} finally {
			if ( is_file( $file ) ) {
				@unlink( $file );
			}
		}
	}

	/**
	 * $wgCacheDirectory/printpdf, or printpdf-cache in the temporary directory without one.
	 */
	private function defaultCacheDirectory(): string {
		$cacheDirectory = $this->getContext()->getConfig()->get( MainConfigNames::CacheDirectory );
		return $cacheDirectory ? "$cacheDirectory/printpdf" : wfTempDir() . '/printpdf-cache';
	}

	/**
	 * The page as one HTML document: content, style modules and local image files, a header
	 * with the site's logo, and the source as CSS custom properties on the root element for
	 * Print.css to place (`--printpdf-sitename`, `--printpdf-permalink`, `--printpdf-revision-date`,
	 * CSS strings).
	 *
	 * @return array{string,string[]} the document, and the local files it shows
	 */
	private function buildDocument( ParserOutput $parserOutput ): array {
		$files = [];
		$config = $this->getContext()->getConfig();
		$title = $this->getTitle();
		$page = $this->getWikiPage();
		$language = $title->getPageLanguage();
		$expandUrl = fn ( string $url ) => $this->urlUtils->expand( $url, PROTO_CANONICAL ) ?? $url;
		$uploads = [ $config->get( MainConfigNames::UploadPath ) => $config->get( MainConfigNames::UploadDirectory ) ];

		$content = $parserOutput->runOutputPipeline( ParserOptions::newFromAnon(), [
			'enableSectionEditLinks' => false,
			'absoluteURLs' => true,
		] )->getContentHolderText();
		$content = self::localizeImages( $content, $uploads, $expandUrl, $files );
		$heading = $parserOutput->getTitleText();
		if ( $heading === '' ) {
			$heading = htmlspecialchars( $title->getPrefixedText() );
		}

		$sitename = $config->get( MainConfigNames::Sitename );
		$logo = SkinModule::getAvailableLogos( $config )['1x'] ?? null;
		$header = $logo === null ? '' : self::localizeImages(
			Html::element( 'img', [ 'class' => 'printpdf-logo', 'src' => $logo, 'alt' => $sitename ] ),
			$uploads + [ $config->get( MainConfigNames::ResourceBasePath ) => MW_INSTALL_PATH ],
			$expandUrl,
			$files
		);
		$source = [
			'--printpdf-sitename' => $sitename,
			'--printpdf-permalink' => $title->getCanonicalURL( [ 'oldid' => $page->getLatest() ] ),
			'--printpdf-revision-date' => $this->contentLanguage->date( $page->getTimestamp() ),
		];
		$style = implode( ' ', array_map(
			static fn ( $name, $value ) => "$name: " . self::cssString( $value ) . ';',
			array_keys( $source ), $source
		) );

		$skinName = $config->get( MainConfigNames::DefaultSkin );
		$css = $this->getStyles( $skinName, $language->getCode(), $content, $parserOutput->getModuleStyles() );

		return [ "<!DOCTYPE html>\n"
			. Html::openElement( 'html', [
				'lang' => $language->getHtmlCode(), 'dir' => $language->getDir(), 'style' => $style,
			] )
			. '<head><meta charset="UTF-8">'
			. Html::element( 'base', [ 'href' => $config->get( MainConfigNames::CanonicalServer ) . '/' ] )
			. Html::element( 'title', [], $title->getPrefixedText() )
			. '<style>' . str_ireplace( '</style', '<\/style', $css ) . '</style>'
			. '</head>'
			. Html::openElement( 'body', [ 'class' => [
				'mediawiki', $language->getDir(), "skin-$skinName", 'printpdf',
				'ns-' . $title->getNamespace(),
			] ] )
			. Html::rawElement( 'div', [ 'class' => 'printpdf-header' ], $header )
			. '<div id="content" class="mw-body">'
			. Html::rawElement( 'h1', [ 'id' => 'firstHeading', 'class' => 'firstHeading mw-first-heading' ], $heading )
			. '<div id="bodyContent"><div id="mw-content-text" class="mw-body-content">'
			. $content
			. '</div></div></div></body></html>', $files ];
	}

	/**
	 * CSS of the default skin's style modules, the content's style modules and site.styles
	 * (MediaWiki:Common.css, MediaWiki:Print.css), in that order, as ResourceLoader serves them
	 * to an anonymous reader. Print-only styles keep their @media print wrapper.
	 *
	 * @param string $skinName
	 * @param string $languageCode the page's language, so directional CSS matches the document
	 * @param string $content HTML the skin inspects to add style modules (legacy thumbnails,
	 *  message boxes, sortable tables, …)
	 * @param string[] $contentModules
	 * @return string
	 */
	private function getStyles(
		string $skinName, string $languageCode, string $content, array $contentModules
	): string {
		$names = [];
		$context = new DerivativeContext( $this->getContext() );
		$output = new OutputPage( $context );
		$output->addHTML( $content );
		$context->setOutput( $output );
		$skin = $this->skinFactory->makeSkin( $skinName );
		$skin->setContext( $context );
		foreach ( $skin->getDefaultModules()['styles'] as $group => $groupModules ) {
			if ( $group !== 'user' ) {
				array_push( $names, ...$groupModules );
			}
		}
		array_push( $names, ...$contentModules );
		$names[] = 'site.styles';

		$modules = [];
		foreach ( array_unique( $names ) as $name ) {
			$module = $this->resourceLoader->getModule( $name );
			if ( $module ) {
				$modules[$name] = $module;
			}
		}
		$rlContext = new ResourceLoaderContext( $this->resourceLoader, new FauxRequest( [
			'lang' => $languageCode,
			'skin' => $skinName,
			'only' => 'styles',
		] ) );
		return $this->resourceLoader->makeModuleResponse( $rlContext, $modules );
	}

	/**
	 * Point image URLs under the given URL paths at the files in their directories, so Chromium
	 * reads them from disk; a file missing there (or resolving outside it) keeps an absolute URL.
	 * Drops lazy loading, which would leave images below the first screen unloaded when
	 * Chromium prints.
	 *
	 * @param string $html
	 * @param array<string,string> $roots URL path => directory, e.g. $wgUploadPath => $wgUploadDirectory
	 * @param callable(string):string $expandUrl relative URL to absolute URL
	 * @param string[] &$files gets the local files the result points at
	 * @return string
	 */
	public static function localizeImages(
		string $html, array $roots, callable $expandUrl, array &$files = []
	): string {
		// Each URL prefix (relative and absolute) => [ URL path, directory ]
		$prefixes = [];
		foreach ( $roots as $urlPath => $directory ) {
			$urlPath = rtrim( $urlPath, '/' );
			foreach ( [ $urlPath, $expandUrl( $urlPath ) ] as $prefix ) {
				$prefixes[$prefix] = [ $urlPath, rtrim( $directory, '/' ) ];
			}
		}
		// Longest prefix first, so /w/images wins over /w
		uksort( $prefixes, static fn ( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
		$prefixPattern = implode( '|', array_map( static fn ( $p ) => preg_quote( $p, '#' ), array_keys( $prefixes ) ) );

		$localizeUrl = static function ( array $url ) use ( $prefixes, $expandUrl, &$files ) {
			[ $urlPath, $directory ] = $prefixes[$url['prefix']];
			// The file's path: without query or fragment, decoded; no NUL (realpath() throws on it)
			$path = rawurldecode( html_entity_decode( preg_replace( '/[?#].*/s', '', $url['rest'] ) ) );
			$root = realpath( $directory );
			$file = str_contains( $path, "\0" ) ? false : realpath( $directory . $path );
			if ( $root !== false && $file !== false && str_starts_with( $file, "$root/" ) && is_file( $file ) ) {
				$files[] = $file;
				return $url['lead'] . self::fileUrl( $file );
			}
			return $url['lead'] . $expandUrl( $urlPath . $url['rest'] );
		};
		// src holds one URL; srcset a comma-separated list of "URL descriptor"
		$localizeAttribute = static fn ( array $attr ) => $attr['open'] . preg_replace_callback(
			$attr['name'] === 'srcset'
				? "#(?<lead>^|,\\s*)(?<prefix>$prefixPattern)(?<rest>/[^\\s,]+)#"
				: "#(?<lead>^)(?<prefix>$prefixPattern)(?<rest>/.*)#s",
			$localizeUrl,
			$attr['value']
		) . '"';

		return preg_replace_callback(
			'#<img\b[^>]*>#',
			static fn ( array $img ) => preg_replace_callback(
				'#(?<open>\s(?<name>src|srcset)=")(?<value>[^"]*)"#',
				$localizeAttribute,
				preg_replace( '#\sloading="lazy"#', '', $img[0] )
			),
			$html
		);
	}

	/**
	 * A CSS string literal (double-quoted, escaped).
	 */
	private static function cssString( string $value ): string {
		return '"' . preg_replace_callback(
			'/["\\\\\n\r\f]/',
			static fn ( $m ) => '\\' . dechex( ord( $m[0] ) ) . ' ',
			$value
		) . '"';
	}

	/**
	 * file:// URL of a local path, each segment percent-encoded.
	 */
	private static function fileUrl( string $path ): string {
		return 'file://' . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/**
	 * @param resource $handle the PDF, opened for reading (stays readable if the cache removes
	 *  the file meanwhile)
	 * @param string $cacheState 'hit' or 'miss'
	 */
	private function sendPdf( $handle, string $cacheState ): void {
		$this->getOutput()->disable();
		$name = $this->getTitle()->getText() . '.pdf';
		$asciiName = preg_replace( '/[^A-Za-z0-9 ._-]/', '_', $name );
		$response = $this->getRequest()->response();
		$response->header( 'Content-Type: application/pdf' );
		$response->header( "Content-Disposition: inline; filename=\"$asciiName\"; filename*=UTF-8''"
			. rawurlencode( $name ) );
		$response->header( 'Content-Length: ' . fstat( $handle )['size'] );
		$response->header( 'X-Robots-Tag: noindex' );
		// Rendered for whoever holds the printpdf right: no shared cache may replay it
		$response->header( 'Cache-Control: private, no-store' );
		// hit: served from PrintPdf's cache; miss: rendered for this request
		$response->header( "X-PrintPdf-Cache: $cacheState" );
		fpassthru( $handle );
		fclose( $handle );
	}

	private function showError( int $status, string $key, string $param = '', ?string $details = null ): void {
		$out = $this->getOutput();
		$out->setStatusCode( $status );
		$out->setPageTitleMsg( $this->msg( 'printpdf-error-title' ) );
		$out->setRobotPolicy( 'noindex,nofollow' );
		$out->addHTML( Html::errorBox( $this->msg( $key )->plaintextParams( $param )->parse() ) );
		if ( $details !== null ) {
			$out->addHTML( Html::element( 'pre', [], $details ) );
		}
	}
}
