<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026 Robin Windey <ro.windey@gmail.com>
 *
 *  @license GNU AGPL version 3 or any later version
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace OCA\WorkflowOcr\Tests\Unit\OcrProcessors;

use OCA\WorkflowOcr\OcrProcessors\CustomCliArgsPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

class CustomCliArgsPolicyTest extends TestCase {
	/**
	 * ocrmypdf options which must never be controlled by a user.
	 */
	private const DANGEROUS_OPTIONS = [
		'--plugin',
		'--sidecar',
		'--user-words',
		'--user-patterns',
		'--tesseract-config',
		'--unpaper-args',
		'--model-dir',
		'--rapidocr-model-dir',
		'--keep-temporary-files',
		'--jobs',
		'--language',
	];

	#[DataProvider('dataProvider_testTokenize')]
	public function testTokenize(string $customCliArgs, array $expectedTokens): void {
		$this->assertSame($expectedTokens, CustomCliArgsPolicy::tokenize($customCliArgs));
	}

	public static function dataProvider_testTokenize(): array {
		return [
			['', []],
			['   ', []],
			['--image-dpi 300', ['--image-dpi', '300']],
			['--title "My Document" --author \'John Doe\'', ['--title', 'My Document', '--author', 'John Doe']],
			["--image-dpi 300\nid", ['--image-dpi', '300', 'id']],
			['--title "unterminated', ['--title', '"unterminated']],
		];
	}

	#[DataProvider('dataProvider_testAllowedArguments')]
	public function testAllowedArguments(string $customCliArgs): void {
		$this->assertNull(CustomCliArgsPolicy::getFirstDisallowedArgument($customCliArgs));
	}

	public static function dataProvider_testAllowedArguments(): array {
		return [
			[''],
			['--image-dpi 300'],
			['--output-type pdf'],
			['--rotate-pages --rotate-pages-threshold 8'],
			['--deskew --clean --clean-final'],
			['-r -d -c -i'],
			['-O 3'],
			['-O3'],
			['--optimize=3'],
			['--title "My Document" --author "John @ Doe"'],
			['--title=@not-a-file'],
			['--title "Single - dash"'],
			['--pdfa-image-compression lossless'],
			['--tesseract-timeout 300 --tesseract-oem 1 --tesseract-pagesegmode 6'],
			['$(id) `id` | & > <'],
		];
	}

	#[DataProvider('dataProvider_testDisallowedArguments')]
	public function testDisallowedArguments(string $customCliArgs, string $expectedDisallowedArgument): void {
		$this->assertSame($expectedDisallowedArgument, CustomCliArgsPolicy::getFirstDisallowedArgument($customCliArgs));
	}

	public static function dataProvider_testDisallowedArguments(): array {
		return [
			// Executes arbitrary python code
			['--plugin /var/www/html/data/user/files/evil.py', '--plugin'],
			['--plugin=/tmp/evil.py', '--plugin=/tmp/evil.py'],
			// The remote backend splits the argument string at every '--'
			['--title "x --plugins /tmp/evil.py --y"', 'x --plugins /tmp/evil.py --y'],
			['--title=a--sidecar', '--title=a--sidecar'],
			['--author "A -- B"', 'A -- B'],
			// ocrmypdf accepts unambiguous abbreviations of long options
			['--plug /tmp/evil.py', '--plug'],
			['--side /tmp/x', '--side'],
			// Option names are case sensitive, unknown options are rejected anyway
			['--PLUGIN /tmp/evil.py', '--PLUGIN'],
			// Quoting doesn't change the argument ocrmypdf receives
			['"--plugin" /tmp/evil.py', '--plugin'],
			// Writes to arbitrary paths
			['--sidecar /var/www/html/evil.php', '--sidecar'],
			['--image-dpi 300 --sidecar=/tmp/x', '--sidecar=/tmp/x'],
			// Reads further arguments from a file, also as value of another option
			['@/var/www/html/data/user/files/args.txt', '@/var/www/html/data/user/files/args.txt'],
			['--title @/tmp/args.txt', '@/tmp/args.txt'],
			['--title "@/tmp/args.txt"', '@/tmp/args.txt'],
			['--author "@someone"', '@someone'],
			// Reads files or passes arguments to other programs
			['--user-words /tmp/words.txt', '--user-words'],
			['--user-patterns /tmp/patterns.txt', '--user-patterns'],
			['--tesseract-config /tmp/config', '--tesseract-config'],
			['--unpaper-args "--foo"', '--unpaper-args'],
			['--model-dir /tmp', '--model-dir'],
			// Keeps temporary files, controlled by admins (global settings) or other settings
			['-k', '-k'],
			['--keep-temporary-files', '--keep-temporary-files'],
			['--jobs 256', '--jobs'],
			['-j 256', '-j'],
			['-j256', '-j256'],
			['-l eng', '-l'],
			['--language eng', '--language'],
			// Combined short flags, end of options marker, stdin marker
			['-rk', '-rk'],
			['-O9', '-O9'],
			['--', '--'],
			['-', '-'],
			// Unknown options
			['--dpi 300', '--dpi'],
			['--version', '--version'],
			// Prefix of '--model-dir', see testNoAllowedOptionIsPrefixOfDangerousOption
			['--mode /tmp', '--mode'],
			// The first disallowed argument is returned
			['--deskew --sidecar /tmp/x --plugin /tmp/y', '--sidecar'],
		];
	}

	/**
	 * ocrmypdf's argument parser resolves unambiguous abbreviations of long options. If an
	 * allow-listed option doesn't exist in the installed ocrmypdf version, its name might
	 * therefore be resolved to a different option. Make sure that this can never be one of
	 * the dangerous options.
	 */
	public function testNoAllowedOptionIsPrefixOfDangerousOption(): void {
		$allowedLongOptions = (new ReflectionClassConstant(CustomCliArgsPolicy::class, 'ALLOWED_LONG_OPTIONS'))->getValue();

		foreach ($allowedLongOptions as $allowedOption) {
			foreach (self::DANGEROUS_OPTIONS as $dangerousOption) {
				$this->assertFalse(
					str_starts_with($dangerousOption, $allowedOption),
					"Allowed option '$allowedOption' is a prefix of dangerous option '$dangerousOption'"
				);
			}
		}
	}

	public function testDangerousOptionsAreNotAllowed(): void {
		foreach (self::DANGEROUS_OPTIONS as $dangerousOption) {
			$this->assertSame($dangerousOption, CustomCliArgsPolicy::getFirstDisallowedArgument($dangerousOption . ' value'));
		}
	}
}
