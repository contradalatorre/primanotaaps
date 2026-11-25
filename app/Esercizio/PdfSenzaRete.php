<?php

namespace App\Esercizio;

use Mpdf\Http\ClientInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * Il client HTTP di mPDF che non esce mai sulla rete (#90, #91): il PDF di un prospetto o di deposito non ha immagini né fogli di stile remoti, quindi ogni richiesta è un errore.
 * `whitelistStreamWrappers` ferma già gli indirizzi con uno schema (`http://`); questo chiude alla radice anche quelli che la lista lascia passare (`//host/x`), e un futuro cambio di configurazione.
 * L'eccezione non è una `InvalidArgumentException`: mPDF quelle le registra e va avanti, qui il PDF non si deve produrre.
 */
final class PdfSenzaRete implements ClientInterface
{
    public function sendRequest(RequestInterface $request)
    {
        throw new RuntimeException('Il PDF non fa richieste di rete: '.$request->getUri());
    }
}
