@extends('core::errors.front-end._base')
<?php $page = pages()->getErrorPageVariables('Unauthorised action', $statusCode); ?>
@section('message', 'You are not authorised to access this area')