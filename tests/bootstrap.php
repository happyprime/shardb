<?php
/**
 * PHPUnit bootstrap.
 *
 * WordPress and the drop-in load in each test's set-up, so separate-process tests can boot
 * another layout.
 *
 * @package SharDB
 */

use HappyPrime\SharDB\Tests\Support\Env;

require dirname( __DIR__ ) . '/vendor/autoload.php';

Env::define_constants();
