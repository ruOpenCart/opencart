<?php
// The English GPL remains authoritative. Keep both notices with the local translation.
require dirname(__DIR__, 2) . '/en-gb/install/step_1.php';

$_['heading_title'] = 'Лицензионное соглашение';
$_['text_step_1'] = 'Ознакомьтесь с GNU GPL версии 3. Условия лицензии определяет английский оригинал.';

$translation = __DIR__ . '/LICENSE.ru.txt';

if (is_file($translation)) {
	$original = $_['text_terms'];
	$paragraphs = preg_split('/\r?\n\r?\n/', trim((string)file_get_contents($translation)));
	$html = '';

	foreach ($paragraphs as $index => $paragraph) {
		$text = htmlspecialchars($paragraph, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		if ($index === 1) {
			$html .= '<details lang="en"><summary>Unofficial translation notice (English)</summary><p>' . $text . '</p></details>';
		} elseif (preg_match('/^(?:\d+\. |Генеральная публичная лицензия GNU\. Редакция|Введение$|ТЕРМИНЫ И УСЛОВИЯ$|КОНЕЦ ОПРЕДЕЛЕНИЙ|Порядок применения условий)/u', $paragraph)) {
			$html .= '<h3>' . $text . '</h3>';
		} else {
			$html .= '<p>' . $text . '</p>';
		}
	}

	$_['text_terms'] = '<details><summary>Оригинал на английском языке</summary><div lang="en">' . $original . '</div></details>' . $html;
}
