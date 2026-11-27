<?php
require_once 'config.php';
session_start();

// Hapus semua session variables
$_SESSION = array();

if (isset($_COOKIE[session_name()])) {
    setcookie(session_name(), '', time() - 3600, '/');
}

session_destroy();

header('Location: login.php');
exit;
?>