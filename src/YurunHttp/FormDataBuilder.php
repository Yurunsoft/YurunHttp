<?php

namespace Yurun\Util\YurunHttp;

abstract class FormDataBuilder
{
    /**
     * 构建form-data body内容.
     *
     * @param mixed                                          $body
     * @param \Yurun\Util\YurunHttp\Http\Psr7\UploadedFile[] $files
     * @param string                                         $boundary
     *
     * @return string
     */
    public static function build($body, $files, &$boundary)
    {
        $result = '';
        if (!\is_array($body))
        {
            parse_str($body, $body);
        }
        $boundary = Random::letter(8, 16);
        foreach ($body as $k => $v)
        {
            $result .= sprintf("--%s\r\nContent-Disposition: form-data; name=\"%s\"\r\n\r\n%s\r\n", $boundary, self::escapeParameter($k), $v);
        }
        foreach ($files as $name => $file)
        {
            $result .= sprintf("--%s\r\nContent-Disposition: form-data; name=\"%s\"; filename=\"%s\"\r\nContent-Type: %s\r\n\r\n", $boundary, self::escapeParameter($name), self::escapeParameter(basename($file->getClientFilename())), self::escapeMediaType($file->getClientMediaType())) . $file->getStream()->getContents() . "\r\n";
        }
        $result .= sprintf("--%s--\r\n", $boundary);

        return $result;
    }

    /**
     * 转义表单字段名、文件名等参数，防止 CRLF 和引号导致的 multipart 头部注入.
     *
     * @param string $value
     *
     * @return string
     */
    private static function escapeParameter($value)
    {
        return str_replace(["\r", "\n", '"', '\\'], '', (string) $value);
    }

    /**
     * 校验媒体类型，非法时使用默认值，防止 CRLF 导致的 multipart 头部注入.
     *
     * @param string $value
     *
     * @return string
     */
    private static function escapeMediaType($value)
    {
        $value = str_replace(["\r", "\n"], '', (string) $value);
        $parts = explode(';', $value, 2);
        if (!preg_match('/^[A-Za-z0-9!#$&^_.+\-]+\/[A-Za-z0-9!#$&^_.+\-]+$/', trim($parts[0])))
        {
            return 'application/octet-stream';
        }

        return $value;
    }
}
