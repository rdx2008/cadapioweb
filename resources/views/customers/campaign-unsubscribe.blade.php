@extends('layout')
@section('page-label', 'Preferências de ofertas')
@section('content')
<section class="card">
    <h1>Ofertas de {{ $storeName }}</h1>
    @unless(session('success'))
        <p>Confirme para parar de receber ofertas desta loja pelo WhatsApp.</p>
        <form method="post" action="{{ route('campaigns.unsubscribe.confirm', $token) }}">
            @csrf
            <button>Parar de receber ofertas</button>
        </form>
    @endunless
</section>
@endsection
