<?php

namespace App\Domain\Mail;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Microsoft Graph, aplikacijska dozvola Mail.Read ograničena politikom pristupa na odobrena sandučad (docs/M365.md).
 * Token se drži u kešu do isteka; tajna se nikad ne loguje.
 */
class GraphMailSource implements MailSource
{
    public function __construct(private readonly array $config) {}

    public function name(): string
    {
        return 'graph';
    }

    public function messages(string $mailbox, Carbon $since): iterable
    {
        $url = sprintf('%s/users/%s/messages', rtrim($this->config['base_url'], '/'), rawurlencode($mailbox));
        $query = [
            '$filter' => sprintf('receivedDateTime ge %s and hasAttachments eq true', $since->copy()->utc()->format('Y-m-d\TH:i:s\Z')),
            '$select' => 'id,internetMessageId,from,subject,receivedDateTime,hasAttachments',
            '$orderby' => 'receivedDateTime asc',
            '$top' => 50,
        ];
        while ($url !== null) {
            $data = $this->get($url, $query);
            $query = [];
            foreach ($data['value'] ?? [] as $m) {
                yield new MailEnvelope(
                    providerId: (string) $m['id'],
                    messageId: (string) ($m['internetMessageId'] ?? $m['id']),
                    fromAddress: (string) ($m['from']['emailAddress']['address'] ?? ''),
                    subject: (string) ($m['subject'] ?? ''),
                    receivedAt: Carbon::parse($m['receivedDateTime'] ?? 'now'),
                    hasAttachments: (bool) ($m['hasAttachments'] ?? false),
                );
            }
            $url = $data['@odata.nextLink'] ?? null;
        }
    }

    public function attachments(string $mailbox, string $providerId): array
    {
        $url = sprintf('%s/users/%s/messages/%s/attachments', rtrim($this->config['base_url'], '/'), rawurlencode($mailbox), rawurlencode($providerId));
        $data = $this->get($url, ['$select' => 'id,name,contentType,size']);
        $out = [];
        foreach ($data['value'] ?? [] as $a) {
            if (($a['@odata.type'] ?? '') === '#microsoft.graph.itemAttachment') {
                continue; // ugniježdene poruke se ne obrađuju
            }
            $out[] = new MailAttachmentInfo((string) $a['id'], (string) ($a['name'] ?? 'prilog'), (string) ($a['contentType'] ?? 'application/octet-stream'), (int) ($a['size'] ?? 0));
        }

        return $out;
    }

    public function download(string $mailbox, string $providerId, string $attachmentId): string
    {
        $url = sprintf('%s/users/%s/messages/%s/attachments/%s', rtrim($this->config['base_url'], '/'), rawurlencode($mailbox), rawurlencode($providerId), rawurlencode($attachmentId));
        $data = $this->get($url, []);
        if (! isset($data['contentBytes'])) {
            throw new RuntimeException('Prilog nema sadržaj (nije fileAttachment).');
        }
        $bytes = base64_decode((string) $data['contentBytes'], true);
        if ($bytes === false) {
            throw new RuntimeException('Sadržaj priloga nije ispravan base64.');
        }

        return $bytes;
    }

    private function get(string $url, array $query): array
    {
        $response = Http::withToken($this->token())->timeout((int) ($this->config['timeout'] ?? 30))->acceptJson()->get($url, $query);
        if ($response->failed()) {
            throw new RuntimeException(sprintf('Graph %d: %s', $response->status(), (string) ($response->json('error.message') ?? 'greška')));
        }

        return $response->json() ?? [];
    }

    private function token(): string
    {
        $key = 'mail_ingest.graph_token.'.md5((string) $this->config['client_id']);

        return Cache::remember($key, now()->addMinutes(50), function () {
            $response = Http::asForm()->timeout(30)->post(sprintf('https://login.microsoftonline.com/%s/oauth2/v2.0/token', $this->config['tenant_id']), [
                'client_id' => $this->config['client_id'],
                'client_secret' => $this->config['client_secret'],
                'scope' => 'https://graph.microsoft.com/.default',
                'grant_type' => 'client_credentials',
            ]);
            if ($response->failed() || ! $response->json('access_token')) {
                throw new RuntimeException('Graph token: '.($response->json('error_description') ?? 'neuspješna prijava aplikacije'));
            }

            return (string) $response->json('access_token');
        });
    }
}
