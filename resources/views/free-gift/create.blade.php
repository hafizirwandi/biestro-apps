@extends('layouts.main-layout.app')
@section('title', 'Create Free Gift')
@section('content')

    <form class="row g-3" method="post" action="{{ route('free-gift.store') }}">
        @csrf
        @include('free-gift._form', ['data' => null])
    </form>

@endsection
@section('script')
    @include('free-gift._script')
@endsection
