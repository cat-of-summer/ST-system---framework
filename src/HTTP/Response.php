<?php

namespace ST_system\HTTP;

/**
 * Билдер ответа: статический вызов создаёт экземпляр, дальше — цепочка на нём.
 * 320 у json() — JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES (выражение в @method не разбирается).
 *
 * @method static self header(string $key, string $value)
 * @method static self headers(array $headers)
 * @method static self status(int $code)
 * @method static self redirect(string $url, int $status = 302)
 * @method static self raw(mixed $data, ?int $status = null)
 * @method static self text(string $text, ?int $status = null)
 * @method static self html(string $html, ?int $status = null)
 * @method static self json(mixed $data, ?int $status = null, int $json_options = 320)
 * @method static self file(string $full_path, string $file_name = '', bool $download = false)
 * @method static self download(string $full_path, string $file_name = '')
 * @method static self stream(callable $callback, int $status = 200)
 * @method static self stream_download(callable $callback, string $file_name, int $status = 200)
 * @method static self cookie(string $name, string $value = '', array $options = [])
 */
final class Response {
    private $status = 200;
    private $headers = [];

    private $content = null;
    private $stream_callback = null;
    private $file_path = null;

    public static function __callStatic(string $name, array $arguments) {
        return  (new static)->$name(...$arguments);
    }
    
    public function __call(string $name, array $arguments) {
        return $this->{$name}(...$arguments);
    }

    private function header(string $key, string $value): self {
        $parts = preg_split('/[\\-_ ]+/', $key);
        $parts = array_map(function ($p) {
            return ucfirst(strtolower($p));
        }, $parts);

        $this->headers[implode('-', $parts)] = $value;
        return $this;
    }

    private function headers(array $headers): self {
        array_walk($headers, fn($value, $key) => $this->header($key, $value));

        return $this;
    }

    private function status(int $code): self {
        $this->status = $code;
        return $this;
    }

    private function redirect(string $url, int $status = 302): self {
        $this->status($status);
        $this->header('Location', $url);

        return $this;
    }

    private function raw($data, ?int $status = null): self {
        if ($status !== null)
            $this->status($status);

        $this->content = $data;

        return $this;
    }

    private function text(string $text, ?int $status = null): self {
        $this->header('Content-Type', 'text/plain; charset=UTF-8');

        $this->raw($text, $status);

        return $this;
    }

    private function html(string $html, ?int $status = null): self {
        $this->header('Content-Type', 'text/html; charset=UTF-8');

        $this->raw($html, $status);

        return $this;
    }

    private function json($data, ?int $status = null, int $json_options = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES): self {
        $encoded = @json_encode($data, $json_options);

        if ($encoded === false)
            throw new \RuntimeException('JSON encoding error: ' . json_last_error_msg());

        $this->header('Content-Type', 'application/json; charset=UTF-8');

        $this->raw($encoded, $status);

        return $this;
    }

    private function file(string $full_path, string $file_name = '', bool $download = false): self {
        if (!is_file($full_path) || !is_readable($full_path))
            throw new \InvalidArgumentException("File not found or not readable: {$full_path}");
        
        $this->file_path = $full_path;

        $file_name = str_replace('"', "'", $file_name != '' ? $file_name : basename($full_path));
        $mime_type = 'application/octet-stream';

        if (function_exists('finfo_open')) {
            $f = finfo_open(FILEINFO_MIME_TYPE);
            if ($f) {
                $m = finfo_file($f, $full_path);
                if (PHP_VERSION_ID < 80100) finfo_close($f);
                if ($m !== false)
                    $mime_type = $m;
                
            }
        } elseif (function_exists('mime_content_type')) {
            $m = mime_content_type($full_path);
            if ($m !== false)
                $mime_type = $m;
        }

        $this->header('Content-Type', $mime_type);

        if ($download)
            $this->header('Content-Disposition', 'attachment; filename="'.$file_name.'"');
        else
            $this->header('Content-Disposition', 'inline; filename="'.$file_name.'"');

        $this->header('Content-Length', (string)filesize($full_path));
        $this->header('ETag', '"'.md5($full_path.'|'.filemtime($full_path).'|'.filesize($full_path)).'"');
        $this->header('Last-Modified', gmdate('D, d M Y H:i:s', filemtime($full_path)).' GMT');

        return $this;
    }

    private function download(string $full_path, string $file_name = ''): self {
        return $this->file($full_path, $file_name, true);
    }

    private function stream(callable $callback, int $status = 200): self {
        $this->stream_callback = $callback;
        $this->status($status);

        return $this;
    }

    private function stream_download(callable $callback, string $file_name, int $status = 200): self {
        $this->header('Content-Type', 'application/octet-stream');
        $this->header('Content-Disposition', 'attachment; filename="'.str_replace('"', "'", $file_name).'"');

        return $this->stream($callback, $status);
    }

    private function cookie(string $name, string $value = '', array $options = []): self {
        setcookie($name, $value, $options);
        return $this;
    }

    public function getStatus(): int {
        return $this->status;
    }

    /** @return array<string,string> заголовки с нормализованными именами (Content-Type) */
    public function getHeaders(): array {
        return $this->headers;
    }

    /** Тело ответа; null у потока и файла - их отдаёт только send(). */
    public function getContent() {
        return $this->content;
    }

    /** Ответ - поток или файл: тело не читается через getContent(), отправка только send(). */
    public function isStream(): bool {
        return is_callable($this->stream_callback) || $this->file_path !== null;
    }

    public function send(): void {
        while (ob_get_level() > 0)
            ob_end_clean();

        http_response_code($this->status);
        header('Status: ' . $this->status, true);
        
        foreach ($this->headers as $k => $v)
            header($k.': '.$v, true);
        
        if (is_callable($this->stream_callback))
            call_user_func($this->stream_callback);
        elseif ($this->file_path != null) {
            $fp = fopen($this->file_path, 'rb');

            if ($fp === false)
                throw new \RuntimeException("Failed to open file: {$this->file_path}");
            
            @set_time_limit(0);

            while (!feof($fp)) {
                $buffer = fread($fp, 8192);

                if ($buffer === false) break;

                echo $buffer;

                if (function_exists('flush')) flush();
            }

            fclose($fp);
        } else
            echo $this->content;

        if (function_exists('fastcgi_finish_request'))
            fastcgi_finish_request();

        exit;
    }
}
