<?php

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/wp-admin/options-general.php') {
    return false;
}
require getcwd() . '/index.php';
