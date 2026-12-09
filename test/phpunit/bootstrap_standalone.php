<?php
/**
 * Lightweight standalone test runner compatible with PHPUnit\Framework\TestCase
 * when Composer PHPUnit is not installed in the Dolibarr environment.
 */

namespace PHPUnit\Framework {
	if (!class_exists('PHPUnit\Framework\AssertionFailedError')) {
		class AssertionFailedError extends \Exception
		{
		}
	}

	if (!class_exists('PHPUnit\Framework\TestCase')) {
		abstract class TestCase
		{
			/** @var ?string */
			protected $expectedExceptionClass = null;

			/** @var ?string */
			protected $expectedExceptionMessagePart = null;

			/** @var int */
			public $assertionCount = 0;

			protected function setUp(): void
			{
			}

			protected function tearDown(): void
			{
			}

			public function expectException(string $exceptionClass): void
			{
				$this->expectedExceptionClass = $exceptionClass;
			}

			public function expectExceptionMessage(string $message): void
			{
				$this->expectedExceptionMessagePart = $message;
			}

			public function assertTrue($condition, string $message = ''): void
			{
				$this->assertionCount++;
				if ($condition !== true) {
					throw new AssertionFailedError($message !== '' ? $message : 'Failed asserting that value is true (got '.var_export($condition, true).').');
				}
			}

			public function assertFalse($condition, string $message = ''): void
			{
				$this->assertionCount++;
				if ($condition !== false) {
					throw new AssertionFailedError($message !== '' ? $message : 'Failed asserting that value is false (got '.var_export($condition, true).').');
				}
			}

			public function assertSame($expected, $actual, string $message = ''): void
			{
				$this->assertionCount++;
				if ($expected !== $actual) {
					throw new AssertionFailedError(
						($message !== '' ? $message.' - ' : '')
						.'Failed asserting that '.var_export($actual, true).' is identical to '.var_export($expected, true).'.'
					);
				}
			}

			public function assertEquals($expected, $actual, string $message = ''): void
			{
				$this->assertionCount++;
				if ($expected != $actual) {
					throw new AssertionFailedError(
						($message !== '' ? $message.' - ' : '')
						.'Failed asserting that '.var_export($actual, true).' equals '.var_export($expected, true).'.'
					);
				}
			}

			public function assertEqualsWithDelta($expected, $actual, float $delta, string $message = ''): void
			{
				$this->assertionCount++;
				if (abs((float) $expected - (float) $actual) > $delta) {
					throw new AssertionFailedError(
						($message !== '' ? $message.' - ' : '')
						.'Failed asserting that '.var_export($actual, true).' is within '.$delta.' of '.var_export($expected, true).'.'
					);
				}
			}

			public function assertNotEmpty($actual, string $message = ''): void
			{
				$this->assertionCount++;
				if (empty($actual)) {
					throw new AssertionFailedError($message !== '' ? $message : 'Failed asserting that value is not empty.');
				}
			}

			public function assertCount(int $expectedCount, $haystack, string $message = ''): void
			{
				$this->assertionCount++;
				$actualCount = is_countable($haystack) ? count($haystack) : -1;
				if ($expectedCount !== $actualCount) {
					throw new AssertionFailedError(
						($message !== '' ? $message.' - ' : '')
						.'Failed asserting count '.$actualCount.' matches expected '.$expectedCount.'.'
					);
				}
			}

			public function assertStringContainsString(string $needle, string $haystack, string $message = ''): void
			{
				$this->assertionCount++;
				if (strpos($haystack, $needle) === false) {
					throw new AssertionFailedError(
						($message !== '' ? $message.' - ' : '')
						.'Failed asserting that '.var_export($haystack, true).' contains '.var_export($needle, true).'.'
					);
				}
			}

			public function assertStringNotContainsString(string $needle, string $haystack, string $message = ''): void
			{
				$this->assertionCount++;
				if (strpos($haystack, $needle) !== false) {
					throw new AssertionFailedError(
						($message !== '' ? $message.' - ' : '')
						.'Failed asserting that '.var_export($haystack, true).' does not contain '.var_export($needle, true).'.'
					);
				}
			}

			public function assertGreaterThan($minimum, $actual, string $message = ''): void
			{
				$this->assertionCount++;
				if (!($actual > $minimum)) {
					throw new AssertionFailedError(
						($message !== '' ? $message.' - ' : '')
						.'Failed asserting that '.var_export($actual, true).' is greater than '.var_export($minimum, true).'.'
					);
				}
			}

			public function assertGreaterThanOrEqual($minimum, $actual, string $message = ''): void
			{
				$this->assertionCount++;
				if (!($actual >= $minimum)) {
					throw new AssertionFailedError(
						($message !== '' ? $message.' - ' : '')
						.'Failed asserting that '.var_export($actual, true).' is greater than or equal to '.var_export($minimum, true).'.'
					);
				}
			}

			public function assertFileExists(string $filename, string $message = ''): void
			{
				$this->assertionCount++;
				if (!file_exists($filename)) {
					throw new AssertionFailedError(
						($message !== '' ? $message.' - ' : '')
						.'Failed asserting that file '.var_export($filename, true).' exists.'
					);
				}
			}

			public static function runStandalone(string $className): int
			{
				$ref = new \ReflectionClass($className);
				$methods = $ref->getMethods(\ReflectionMethod::IS_PUBLIC);
				$passed = 0;
				$failed = 0;
				$assertions = 0;

				foreach ($methods as $method) {
					if (strpos($method->getName(), 'test') !== 0) {
						continue;
					}
					/** @var self $instance */
					$instance = $ref->newInstance();
					$instance->expectedExceptionClass = null;
					$instance->expectedExceptionMessagePart = null;

					try {
						$instance->setUp();
						$method->invoke($instance);
						$instance->tearDown();

						if ($instance->expectedExceptionClass !== null) {
							$failed++;
							fwrite(STDERR, "FAIL {$className}::{$method->getName()} - Expected exception {$instance->expectedExceptionClass} was not thrown.\n");
						} else {
							$passed++;
							$assertions += $instance->assertionCount;
							echo "PASS {$className}::{$method->getName()}\n";
						}
					} catch (\Throwable $e) {
						try {
							$instance->tearDown();
						} catch (\Throwable $ignored) {
						}
						if ($instance->expectedExceptionClass !== null && is_a($e, $instance->expectedExceptionClass)) {
							if ($instance->expectedExceptionMessagePart !== null && strpos($e->getMessage(), $instance->expectedExceptionMessagePart) === false) {
								$failed++;
								fwrite(STDERR, "FAIL {$className}::{$method->getName()} - Exception message '{$e->getMessage()}' did not contain '{$instance->expectedExceptionMessagePart}'.\n");
							} else {
								$passed++;
								$assertions++;
								echo "PASS {$className}::{$method->getName()}\n";
							}
						} else {
							$failed++;
							fwrite(STDERR, "FAIL {$className}::{$method->getName()} - ".get_class($e).": {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n");
						}
					}
				}

				echo sprintf("\nSummary [%s]: %d passed, %d failed, %d assertions\n", $className, $passed, $failed, $assertions);
				return ($failed === 0 && $passed > 0) ? 0 : 1;
			}
		}
	}
}
