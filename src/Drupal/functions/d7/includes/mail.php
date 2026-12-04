<?php

/**
 * @file
 * Drupal 7 functions from includes/mail.
 */

declare(strict_types=1);

if (!function_exists('drupal_mail')) {
	/**
	 * Builds and sends a module mail, as Drupal 7's drupal_mail() did.
	 *
	 * The Drupal 11 mail manager builds the message and runs hook_mail() and hook_mail_alter().
	 * The from address is applied to the headers before sending, as Drupal 7 applied it to the message.
	 *
	 * @param string $module
	 *   The module that owns the mail key.
	 * @param string $key
	 *   The mail key, unique within the module.
	 * @param string $to
	 *   The recipient address.
	 * @param string $language
	 *   The language code of the message.
	 * @param array $params
	 *   Parameters for hook_mail().
	 * @param string|null $from
	 *   The sender address. Null uses the site mail address.
	 * @param bool $send
	 *   Whether to send the message.
	 *
	 * @return array
	 *   The message, with result set when it was sent.
	 */
	function drupal_mail($module, $key, $to, $language, $params = [], $from = null, $send = true)
	{
		$mailManager = \Drupal::service('plugin.manager.mail');
		$message = $mailManager->mail($module, $key, $to, $language, $params, null, false);
		if ($from !== null) {
			$message['from'] = $from;
			$message['headers']['From'] = $from;
			$message['headers']['Sender'] = $from;
			$message['headers']['Return-Path'] = $from;
		}
		if ($send) {
			$message['result'] = empty($message['send'])
				? null
				: $mailManager->getInstance(['module' => $module, 'key' => $key])->mail($message);
		}
		return $message;
	}
}

if (!function_exists('drupal_html_to_text')) {
	/**
	 * Converts HTML to plain text for mail, as Drupal 7's drupal_html_to_text() did.
	 *
	 * Links become their label with a numbered footnote, and the text is wrapped for format=flowed mail.
	 *
	 * @param string $string
	 *   The HTML.
	 * @param array|null $allowedTags
	 *   The tags to keep. Null keeps every supported tag.
	 *
	 * @return string
	 *   The plain text.
	 */
	function drupal_html_to_text($string, $allowedTags = null)
	{
		static $supportedTags;
		if (empty($supportedTags)) {
			$supportedTags = [
				'a',
				'em',
				'i',
				'strong',
				'b',
				'br',
				'p',
				'blockquote',
				'ul',
				'ol',
				'li',
				'dl',
				'dt',
				'dd',
				'h1',
				'h2',
				'h3',
				'h4',
				'h5',
				'h6',
				'hr',
			];
		}

		$allowedTags = isset($allowedTags)
			? array_intersect($supportedTags, $allowedTags)
			: $supportedTags;
		$string = _filter_htmlcorrector(filter_xss($string, $allowedTags));

		$string = preg_replace('!</?(em|i)((?> +)[^>]*)?>!i', '/', $string);
		$string = preg_replace('!</?(strong|b)((?> +)[^>]*)?>!i', '*', $string);

		_anachron_d7_html_to_mail_urls(null, true);
		$pattern = '@(<a[^>]+?href="([^"]*)"[^>]*?>(.+?)</a>)@i';
		$string = preg_replace_callback($pattern, '_anachron_d7_html_to_mail_urls', $string);
		$urls = _anachron_d7_html_to_mail_urls();
		$footnotes = '';
		if (count($urls)) {
			$footnotes .= "\n";
			for ($i = 0, $max = count($urls); $i < $max; $i++) {
				$footnotes .= '[' . ($i + 1) . '] ' . $urls[$i] . "\n";
			}
		}

		$split = preg_split('/<([^>]+?)>/', $string, -1, PREG_SPLIT_DELIM_CAPTURE);

		$tag = false;
		$casing = null;
		$output = '';
		$indent = [];
		$lists = [];
		foreach ($split as $value) {
			$chunk = null;

			if ($tag) {
				[$tagname] = explode(' ', strtolower($value), 2);
				switch ($tagname) {
					case 'ul':
						array_unshift($lists, '*');
						break;

					case 'ol':
						array_unshift($lists, 1);
						break;

					case '/ul':
					case '/ol':
						array_shift($lists);
						$chunk = '';
						break;

					case 'blockquote':
						$indent[] = count($lists) ? ' "' : '>';
						break;

					case 'li':
						$indent[] =
							isset($lists[0]) && is_numeric($lists[0])
								? ' ' . $lists[0]++ . ') '
								: ' * ';
						break;

					case 'dd':
						$indent[] = '    ';
						break;

					case 'h3':
						$indent[] = '.... ';
						break;

					case 'h4':
						$indent[] = '.. ';
						break;

					case '/blockquote':
						if (count($lists)) {
							$output = rtrim($output, "> \n") . "\"\n";
							$chunk = '';
						}
					// falls through to the item cleanup
					case '/li':
					case '/dd':
						array_pop($indent);
						break;

					case '/h3':
					case '/h4':
						array_pop($indent);
					// falls through to the blank line after a heading
					case '/h5':
					case '/h6':
						$chunk = '';
						break;

					case 'h1':
						$indent[] = '======== ';
						$casing = 'drupal_strtoupper';
						break;

					case 'h2':
						$indent[] = '-------- ';
						$casing = 'drupal_strtoupper';
						break;

					case '/h1':
					case '/h2':
						$casing = null;
						$output = _anachron_d7_html_to_text_pad(
							$output,
							$tagname == '/h1' ? '=' : '-',
							' ',
						);
						array_pop($indent);
						$chunk = '';
						break;

					case 'hr':
						$output .= _anachron_d7_wrap_mail('', implode('', $indent)) . "\n";
						$output = _anachron_d7_html_to_text_pad($output, '-');
						break;

					case '/p':
					case '/dl':
						$chunk = '';
						break;
				}
			} else {
				$value = trim(decode_entities($value));
				if (drupal_strlen($value)) {
					$chunk = $value;
				}
			}

			if ($chunk !== null) {
				if ($casing !== null) {
					$chunk = $casing($chunk);
				}
				$output .= _anachron_d7_wrap_mail($chunk, implode('', $indent)) . MAIL_LINE_ENDINGS;
				$indent = array_map('_anachron_d7_html_to_text_clean', $indent);
			}

			$tag = !$tag;
		}

		return $output . $footnotes;
	}
}
