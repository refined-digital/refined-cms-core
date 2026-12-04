@extends('core::errors.front-end._base')
@section('title', 'Error')
<?php $page = pages()->getErrorPageVariables('Whoops', $statusCode); ?>
@section('message', 'Whoops, looks like something went wrong.')
