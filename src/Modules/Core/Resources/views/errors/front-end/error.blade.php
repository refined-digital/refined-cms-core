@extends('core::errors.front-end._base')
<?php $page = pages()->getErrorPageVariables($title, $statusCode); ?>
@section('message', $message)
