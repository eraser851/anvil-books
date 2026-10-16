@extends('errors.minimal')

@section('code', $exception->getStatusCode())
@section('title', 'The request could not be completed')
@section('message', 'Check the address and try again.')
