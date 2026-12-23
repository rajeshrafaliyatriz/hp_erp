<?php
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$cases = [
  "plain@example.com",
  "\"a\\r\n\\nBcc:v@evil.com\"@example.com",
  "\"a b\"@example.com",
  "a@b",
  "a@[127.0.0.1]",
  "a+b@example.com",
  "user@exa mple.com",
  "ünï@example.com",
  "a@example.com\r\nBcc: x@evil.com",
  "a@example.com,b@example.com",
  "\"<script>\"@example.com",
  "x@localhost",
];
foreach ($cases as $c) {
  $f = filter_var($c, FILTER_VALIDATE_EMAIL) !== false;
  $s = 'n/a';
  try { $a = new Symfony\Component\Mime\Address($c); $s = 'ok:' . json_encode($a->getAddress()); } catch (Throwable $e) { $s = 'rejected:' . get_class($e); }
  echo json_encode($c), "  filter=", var_export($f, true), "  symfony=", $s, "\n";
}
