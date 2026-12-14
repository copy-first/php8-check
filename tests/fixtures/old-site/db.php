<?php
class Page
{
    function Page($title)
    {
        $this->title = $title;
    }
}
if (function_exists('get_magic_quotes_gpc') && get_magic_quotes_gpc()) {
    $_GET = array_map('stripslashes', $_GET);
}
