<?php

namespace ED;

// Function which allows us to test if the user is logged in, before the init action
function early_user_logged_in() {
  return isset($_COOKIE[LOGGED_IN_COOKIE]) && $_COOKIE[LOGGED_IN_COOKIE] ? true : false;
}

// Whether the request carries an Authorization header (e.g. a member's token, or application password).
// Some Apache/CGI setups only expose it as REDIRECT_HTTP_AUTHORIZATION, or as PHP_AUTH_USER for Basic auth.
function request_has_authorization() {
  return !empty($_SERVER['HTTP_AUTHORIZATION'])
    || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])
    || !empty($_SERVER['PHP_AUTH_USER']);
}
