<?php

$content = static fn (string $file) => json_decode(
    file_get_contents(resource_path('content/'.$file.'.json')), true, flags: JSON_THROW_ON_ERROR
);

return [
    'ru' => $content('public-pages'),
    'en' => $content('public-pages.en'),
    'ui' => $content('public-ui'),
];
