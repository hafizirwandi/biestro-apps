@extends('layouts.main-layout.app')
@section('title', 'Edit Free Gift')
@section('content')

    <form class="row g-3" method="post" action="{{ route('free-gift.update', $data->id) }}">
        @csrf
        @method('PUT')
        @include('free-gift._form')
    </form>

@endsection
@section('script')
    @include('free-gift._script')
@endsection
