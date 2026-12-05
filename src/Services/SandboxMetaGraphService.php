<?php
// src/Services/SandboxMetaGraphService.php
declare(strict_types=1);

namespace ModerationHub\Services;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use ReflectionProperty;

/**
 * Meta Graph "di prova" per la sezione Test (Enterprise): stessa classe di produzione, ma il client
 * HTTP non esce mai in rete. Ogni richiesta viene registrata e riceve una risposta di successo, così
 * la moderazione gira esattamente come in produzione e si vede cosa SAREBBE stato fatto su Facebook
 * (nascondere, rispondere, eliminare) senza toccare la pagina.
 */
class SandboxMetaGraphService extends MetaGraphService
{
    /** @var list<array{method:string,path:string,query:array<string,mixed>,body:array<string,mixed>}> */
    public array $requests = [];

    public function __construct()
    {
        parent::__construct('sandbox', 'sandbox');

        $handler = function (RequestInterface $req) {
            parse_str($req->getUri()->getQuery(), $query);
            unset($query['access_token']); // mai registrare il token
            $raw  = (string) $req->getBody();
            $body = json_decode($raw, true);
            if (!is_array($body)) {
                $body = [];
                parse_str($raw, $body);
            }
            // Chiavi sempre stringa, per il tipo del registro
            $query = array_combine(array_map('strval', array_keys($query)), $query);
            $body  = array_combine(array_map('strval', array_keys($body)), $body);
            $this->requests[] = [
                'method' => $req->getMethod(),
                'path'   => (string) preg_replace('#^/?v\d+\.\d+/#', '', ltrim($req->getUri()->getPath(), '/')),
                'query'  => $query,
                'body'   => $body,
            ];
            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'success'      => true,
                'id'           => 'sandbox_' . bin2hex(random_bytes(4)),
                'from'         => ['id' => 'sandbox_page', 'name' => 'Pagina di prova'],
                'created_time' => date('c'),
            ])));
        };

        (new ReflectionProperty(MetaGraphService::class, 'http'))->setValue($this, new Client([
            'base_uri' => 'https://sandbox.invalid/v19.0/',
            'handler'  => HandlerStack::create($handler),
        ]));
    }

    /**
     * Azioni che avrebbero modificato la pagina (le letture sono escluse).
     *
     * @return list<array{type:string,text?:string}>
     */
    public function plannedActions(): array
    {
        $out = [];
        foreach ($this->requests as $r) {
            if ($r['method'] === 'DELETE') {
                $out[] = ['type' => 'delete'];
            } elseif ($r['method'] === 'POST' && ($r['query']['is_hidden'] ?? '') === 'true') {
                $out[] = ['type' => 'hide'];
            } elseif ($r['method'] === 'POST' && ($r['query']['is_hidden'] ?? '') === 'false') {
                $out[] = ['type' => 'unhide'];
            } elseif ($r['method'] === 'POST' && str_ends_with($r['path'], '/comments') && isset($r['body']['message'])) {
                $out[] = ['type' => 'reply', 'text' => (string) $r['body']['message']];
            }
        }
        return $out;
    }
}
