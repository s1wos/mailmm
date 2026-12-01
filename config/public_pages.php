<?php

return json_decode(file_get_contents(resource_path('content/public-pages.json')), true, flags: JSON_THROW_ON_ERROR);
