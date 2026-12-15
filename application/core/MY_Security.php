<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Keeps xss_clean() from corrupting ordinary text that contains a percent sign.
 *
 * The core filter URL-decodes its input, ignoring whitespace after the "%", so
 * "a 49% fall in" has "% fa" turned into the raw byte 0xFA. That is not valid
 * UTF-8: SQL Server rejects the whole query, and the text is damaged elsewhere.
 */
class MY_Security extends CI_Security
{
	/** Stand-in for "%" while the core filter runs (U+E000, private use) */
	const PERCENT_PLACEHOLDER = "\xEE\x80\x80";

	public function xss_clean($str, $is_image = FALSE)
	{
		// Arrays come back through here one value at a time
		if ( ! is_string($str) || strpos($str, '%') === FALSE)
		{
			return parent::xss_clean($str, $is_image);
		}

		$str = str_replace(self::PERCENT_PLACEHOLDER, '', $str);

		// Only bytes 0x80-0xFF are matched. Encoded ASCII, which is what can
		// hide markup or script, is still decoded and filtered by the core.
		$protected = preg_replace_callback(
			'/(?:%\s*[89a-f]\s*[0-9a-f])+/i',
			function ($matches)
			{
				$is_encoded_text = ! preg_match('/\s/', $matches[0])
					&& preg_match('//u', rawurldecode($matches[0]));

				return $is_encoded_text
					? $matches[0]
					: str_replace('%', self::PERCENT_PLACEHOLDER, $matches[0]);
			},
			$str
		);

		$result = parent::xss_clean($protected === NULL ? $str : $protected, $is_image);

		return is_string($result)
			? str_replace(self::PERCENT_PLACEHOLDER, '%', $result)
			: $result;
	}
}
