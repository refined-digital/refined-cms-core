@extends('core::errors.front-end._base')
<?php $page = pages()->getErrorPageVariables('Page Expired', $statusCode); ?>
@section('message', 'This page has expired, please go back, refresh and try again.')
