<?php
/**
 * Exception thrown in place of wp_die().
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Support;

/**
 * Signals that WordPress tried to end the request.
 */
final class WpDieException extends \RuntimeException {
}
