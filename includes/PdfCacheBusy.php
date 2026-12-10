<?php

namespace MediaWiki\Extension\PrintPdf;

use RuntimeException;

/**
 * No ticket, page lock or render slot became free in time: the client should retry later.
 */
class PdfCacheBusy extends RuntimeException {
}
