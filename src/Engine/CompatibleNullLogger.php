<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Engine;

use Psr\Log\LoggerInterface;

/**
 * PSR-3 logger implementation whose method signatures are compatible with
 * psr/log v1, v2, and v3 simultaneously (untyped $message + : void return).
 *
 * Avoids Loupe's PrefixDecoratedLogger / psr/log v3 NullLogger fatal errors
 * when another WordPress plugin has already loaded psr/log 1.x.
 */
final class CompatibleNullLogger implements LoggerInterface {
	public function emergency( $message, array $context = [] ): void {}

	public function alert( $message, array $context = [] ): void {}

	public function critical( $message, array $context = [] ): void {}

	public function error( $message, array $context = [] ): void {}

	public function warning( $message, array $context = [] ): void {}

	public function notice( $message, array $context = [] ): void {}

	public function info( $message, array $context = [] ): void {}

	public function debug( $message, array $context = [] ): void {}

	public function log( $level, $message, array $context = [] ): void {}
}
