<?php
namespace local_coderunner_agent;

defined('MOODLE_INTERNAL') || die();

/**
 * Server-side client for the Agent API (FastAPI).
 *
 * Only Moodle talks to the Agent API: requests go over the Docker network and carry the
 * shared secret in X-CRA-Token (docs/lti-1.3-integration.md §6.4 H5). The secret is
 * written to the plugin config from AGENT_SHARED_SECRET by moodle/entrypoint.sh.
 */
class agent_api {

    private string $base_url;
    private string $token;

    public function __construct() {
        $configured = get_config('local_coderunner_agent', 'agent_url');
        $this->base_url = !empty($configured) ? rtrim($configured, '/') : 'http://cra-agent:8001';
        $this->token = (string) get_config('local_coderunner_agent', 'agent_shared_secret');
    }

    /**
     * @return array{status: int, body: string, content_disposition: string}
     */
    public function get(string $endpoint, array $params = []): array {
        $url = $this->base_url . $endpoint;
        if ($params) {
            // Moodle sets arg_separator.output to "&amp;"; without an explicit "&" every
            // parameter after the first reaches the Agent API as "amp;name" and is ignored.
            $url .= '?' . http_build_query($params, '', '&');
        }
        $accept = (strpos($endpoint, '/export') !== false) ? '*/*' : 'application/json';
        return $this->request('GET', $url, null, $accept, 30);
    }

    /**
     * HTTP status of GET /health with a short timeout (0 = not reachable).
     *
     * @return int
     */
    public function health(): int {
        return $this->request('GET', $this->base_url . '/health', null, 'application/json', 5)['status'];
    }

    /**
     * @return array{status: int, body: string, content_disposition: string}
     */
    public function post(string $endpoint, string $json_body): array {
        return $this->request('POST', $this->base_url . $endpoint, $json_body, 'application/json', 60);
    }

    /**
     * @return array{status: int, body: string, content_disposition: string}
     */
    public function patch(string $endpoint, string $json_body): array {
        return $this->request('PATCH', $this->base_url . $endpoint, $json_body, 'application/json', 30);
    }

    private function request(string $method, string $url, ?string $body, string $accept, int $timeout): array {
        $headers = ['Accept: ' . $accept];
        if ($this->token !== '') {
            $headers[] = 'X-CRA-Token: ' . $this->token;
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CUSTOMREQUEST  => $method,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        $options[CURLOPT_HTTPHEADER] = $headers;

        $ch = curl_init($url);
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $header_size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        if ($response === false) {
            return ['status' => 0, 'body' => '', 'content_disposition' => ''];
        }
        return [
            'status' => $status,
            'body' => substr($response, $header_size),
            'content_disposition' => self::parse_content_disposition(substr($response, 0, $header_size)),
        ];
    }

    private static function parse_content_disposition(string $headers): string {
        foreach (preg_split('/\r\n|\n|\r/', $headers) as $line) {
            if (stripos($line, 'Content-Disposition:') === 0) {
                return trim(substr($line, strlen('Content-Disposition:')));
            }
        }
        return '';
    }
}
