@extends('errors.minimal')

@section('code', $exception->getStatusCode())
@section('title', 'Something went wrong')
@section('message', 'The page could not be shown because of a problem on our side. Try again in a moment.')
