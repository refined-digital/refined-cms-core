@extends('core::errors.front-end._base')
@section('title', 'Service Unavailable')
<?php $page = pages()->getErrorPageVariables('Service Unavailable', $statusCode); ?>
@section('message', 'Be right back.')
