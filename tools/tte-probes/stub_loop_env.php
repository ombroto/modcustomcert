<?php
namespace customcertelement_tte\form {
    class signing_form {
        const FORM_ID = 'tte-form';
        const INPUT_ID = 'tte-input';
        const SUBMIT_ID = 'tte-submit';
    }
}
namespace {
    class moodle_url {
        public $url;
        public function __construct($url) { $this->url = $url; }
        public function out($escaped = true) { return $this->url; }
    }
    function get_string($key, $component = '', $a = null) {
        if (is_object($a)) {
            $parts = [];
            foreach ((array) $a as $k => $v) { $parts[] = $k . '=' . $v; }
            return $key . '(' . implode(',', $parts) . ')';
        }
        return $key;
    }
    function sesskey() { return 'sess'; }
}
