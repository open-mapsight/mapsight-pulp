<?php

declare(strict_types=1);

namespace OpenMapsight\pulpconcert\Ocpi2;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use RuntimeException;
use SimpleXMLElement;

/**
 * Unwraps an OCPI2 SOAP `Envelope/Body/getResponse/dataList` into a `SimpleXMLElement`.
 *
 * Accepts incoming files whose `content` is either an already-parsed `SimpleXMLElement`
 * (with or without XML namespaces stripped) or a raw XML string.
 */
class UnwrapSoapDataListHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['options'];
    }

    public function onFile(File $file): void
    {
        $options = is_array($this->cp->options) ? $this->cp->options : [];
        $strict = (bool) ($options['strict'] ?? true);

        $xml = $this->resolveXml($file->content);
        $dataList = $xml !== null ? self::extractDataList($xml) : null;

        if ($dataList === null) {
            if ($strict) {
                throw new RuntimeException('SOAP response in "' . $file->fileName . '" does not contain Body/getResponse/dataList');
            }

            return;
        }

        $newFile = new File($file->fileName);
        $newFile->srcFileName = $file->srcFileName;
        $newFile->content = $dataList;
        $this->pushFile($newFile);
    }

    /**
     * Extract the `dataList` element from a parsed SOAP response `SimpleXMLElement`.
     */
    public static function extractDataList(SimpleXMLElement $xml): ?SimpleXMLElement
    {
        if (isset($xml->Body->getResponse->dataList)) {
            $node = $xml->Body->getResponse->dataList;
            if ($node instanceof SimpleXMLElement) {
                return $node;
            }
        }

        $nodes = $xml->xpath(".//*[local-name()='Body']/*[local-name()='getResponse']/*[local-name()='dataList']");
        if (is_array($nodes) && isset($nodes[0]) && $nodes[0] instanceof SimpleXMLElement) {
            return $nodes[0];
        }

        return null;
    }

    private function resolveXml(mixed $content): ?SimpleXMLElement
    {
        if ($content instanceof SimpleXMLElement) {
            return $content;
        }
        if (!is_string($content) || trim($content) === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $parsed = simplexml_load_string($content);

            return $parsed instanceof SimpleXMLElement ? $parsed : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
