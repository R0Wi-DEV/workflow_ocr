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

namespace OCA\WorkflowOcr\OcrProcessors;

/**
 * Decides which user supplied custom ocrmypdf CLI arguments ('customCliArgs') may be
 * passed to ocrmypdf at all.
 *
 * Quoting the arguments (see CommandLineUtils) prevents shell injection, but ocrmypdf
 * itself offers options which must never be controlled by an ordinary user, because the
 * OCR operation is available for user scoped flows:
 *
 *  - '--plugin <file.py>' imports and executes an arbitrary Python file
 *  - '--sidecar <file>' writes the recognized text to an arbitrary path
 *  - '@<file>' makes ocrmypdf read further arguments from a file (fromfile_prefix_chars)
 *  - '--user-words', '--user-patterns', '--tesseract-config', '--unpaper-args', ...
 *    read files or pass arguments on to other programs
 *
 * Therefore only options from the allow-list below are accepted, compared by their exact
 * name. ocrmypdf's argument parser accepts unambiguous abbreviations of long options
 * (e.g. '--plug' for '--plugin'), so a deny-list would be bypassable, while an exact
 * allow-list is not. Options added to ocrmypdf in the future are rejected until they are
 * added here. Because of the abbreviation handling, an allowed option name must never be
 * a prefix of a dangerous option (e.g. '--mode' is a prefix of '--model-dir'), otherwise
 * it could resolve to that option with an ocrmypdf version which doesn't know the allowed
 * option itself (see CustomCliArgsPolicyTest).
 *
 * Arguments containing '--' anywhere but at the start of an option are rejected too,
 * because the remote backend splits the argument string at every '--' (see
 * isAllowedArgument()).
 *
 * Both the settings validation (WorkflowSettings) and the commandline creation
 * (CommandLineUtils) use this class, so that they always agree on how the value is split
 * into single arguments and which of them are allowed.
 */
final class CustomCliArgsPolicy {
	/**
	 * Long options (without value) which may be used in the custom CLI arguments. An
	 * option's value may be given as separate argument or via '--option=value'.
	 */
	private const ALLOWED_LONG_OPTIONS = [
		// Metadata
		'--title',
		'--author',
		'--subject',
		'--keywords',
		// Page handling and image preprocessing
		'--rotate-pages',
		'--rotate-pages-threshold',
		'--deskew',
		'--clean',
		'--clean-final',
		'--remove-background',
		'--remove-vectors',
		'--oversample',
		'--image-dpi',
		'--pages',
		// OCR behaviour
		'--skip-text',
		'--force-ocr',
		'--redo-ocr',
		'--skip-big',
		'--max-image-mpixels',
		'--max-ocr-image-mpixels',
		'--invalidate-digital-signatures',
		'--tagged-pdf-mode',
		'--continue-on-soft-render-error',
		'--ocr-engine',
		'--tesseract-pagesegmode',
		'--tesseract-oem',
		'--tesseract-thresholding',
		'--tesseract-timeout',
		'--tesseract-non-ocr-timeout',
		'--tesseract-downsample-large-images',
		'--tesseract-downsample-above',
		// Output
		'--output-type',
		'--pdf-renderer',
		'--rasterizer',
		'--pdfa-backend',
		'--pdfa-image-compression',
		'--color-conversion-strategy',
		'--optimize',
		'--jpeg-quality',
		'--jpg-quality',
		'--png-quality',
		'--jbig2-lossy',
		'--jbig2-page-group-size',
		'--jbig2-threshold',
		'--ghostscript-jpeg-quality',
		'--ghostscript-jpeg-maxdpi',
		'--fast-web-view',
		// Logging / runtime
		'--quiet',
		'--verbose',
		'--no-progress-bar',
		'--use-threads',
		'--no-use-threads',
	];

	/**
	 * Short options which may be used in the custom CLI arguments. Short options have to
	 * be passed one by one (no combined flags like '-rd').
	 */
	private const ALLOWED_SHORT_OPTIONS = [
		'-r', // --rotate-pages
		'-d', // --deskew
		'-c', // --clean
		'-i', // --clean-final
		'-s', // --skip-text
		'-f', // --force-ocr
		'-O', // --optimize
		'-q', // --quiet
		'-v', // --verbose
	];

	/**
	 * Short options with an attached value which may be used (e.g. '-O3').
	 */
	private const ALLOWED_SHORT_OPTION_WITH_VALUE_REGEX = '/^-O[0-3]$/';

	/**
	 * Splits a commandline string into single arguments, honoring single- and double quoted
	 * values (e.g. '--title "My Document"' results in the two tokens '--title' and
	 * 'My Document'). An unterminated quote is treated as a literal character.
	 *
	 * @return string[]
	 */
	public static function tokenize(string $customCliArgs): array {
		$matchCount = preg_match_all(
			'/"([^"]*)"|\'([^\']*)\'|(\S+)/',
			$customCliArgs,
			$matches,
			PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
		);

		if (!$matchCount) {
			return [];
		}

		$tokens = [];
		foreach ($matches as $match) {
			$tokens[] = $match[1] ?? $match[2] ?? $match[3] ?? '';
		}

		return $tokens;
	}

	/**
	 * Returns the first argument of the given custom CLI arguments which is not allowed
	 * to be passed to ocrmypdf, or null if all of them are allowed.
	 */
	public static function getFirstDisallowedArgument(string $customCliArgs): ?string {
		foreach (self::tokenize($customCliArgs) as $token) {
			if (!self::isAllowedArgument($token)) {
				return $token;
			}
		}
		return null;
	}

	private static function isAllowedArgument(string $token): bool {
		// ocrmypdf reads additional arguments from files given as '@<file>' (no matter
		// at which position, so this also applies to values of other options)
		if (str_starts_with($token, '@')) {
			return false;
		}

		// The remote backend (workflow_ocr_backend) doesn't use ocrmypdf's argument parser
		// but splits the whole argument string at every '--' and turns each part into an
		// ocrmypdf API keyword argument. A '--' inside of a (quoted) value, e.g.
		// '--title "x --plugins /tmp/evil.py"', would therefore smuggle in another option
		// after our token based check. So '--' is only accepted as the prefix of an option.
		if (str_contains(str_starts_with($token, '--') ? substr($token, 2) : $token, '--')) {
			return false;
		}

		// Values of options (or anything else which isn't an option at all). Stray values
		// make ocrmypdf fail with an 'unrecognized arguments' error.
		if (!str_starts_with($token, '-')) {
			return true;
		}

		if (str_starts_with($token, '--')) {
			// Compare the option's exact name, a value may be attached via '='.
			// This also rejects '--' (end of options marker).
			$name = explode('=', $token, 2)[0];
			return in_array($name, self::ALLOWED_LONG_OPTIONS, true);
		}

		return in_array($token, self::ALLOWED_SHORT_OPTIONS, true)
			|| preg_match(self::ALLOWED_SHORT_OPTION_WITH_VALUE_REGEX, $token) === 1;
	}
}
