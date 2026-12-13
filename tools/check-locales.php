<?php

use Symfony\Component\Yaml\Yaml;

require $argv[1] ?? dirname(__DIR__).'/vendor/autoload.php';
function localeKeys(string $locale): array {
    $data = Yaml::parseFile(dirname(__DIR__).'/locale/'.$locale.'.yml')['leaflow-cloud'];
    $keys = [];
    foreach ($data as $section => $strings) {
        foreach ($strings as $name => $value) {
            if (!is_string($value) || trim($value) === '') throw new RuntimeException("Invalid $locale $section.$name");
            preg_match_all('/\{\w+\}/', $value, $vars);
            sort($vars[0]);
            $keys["$section.$name"] = $vars[0];
        }
    }
    ksort($keys);
    return $keys;
}
$keys = localeKeys('en');
if ($keys !== localeKeys('zh-Hans')) throw new RuntimeException('English and Chinese locale entries or placeholders differ');
echo 'OK   '.count($keys)." locale keys and placeholders\n";
