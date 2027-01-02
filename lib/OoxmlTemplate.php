<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice;

use DOMDocument;
use DOMXPath;
use ZipArchive;

/**
 * Turns a copy of an OOXML template (.dotx, .xltx, .potx) into a regular
 * document. The two differ only in the content type of the main part.
 */
class OoxmlTemplate {

    private const PREFIX = "application/vnd.openxmlformats-officedocument.";

    /** Template mimetype => document mimetype. The main part's content type is the mimetype plus ".main+xml". */
    private const MIMETYPES = [
        self::PREFIX . "wordprocessingml.template" => self::PREFIX . "wordprocessingml.document",
        self::PREFIX . "spreadsheetml.template" => self::PREFIX . "spreadsheetml.sheet",
        self::PREFIX . "presentationml.template" => self::PREFIX . "presentationml.presentation",
    ];

    /**
     * The mimetype of the documents made from a template, or the given mimetype
     * if it is not an OOXML template.
     */
    public static function documentMimetype(string $mimetype): string {
        return self::MIMETYPES[$mimetype] ?? $mimetype;
    }

    /**
     * The template mimetype that belongs to a document mimetype, if it has one.
     */
    public static function templateMimetype(string $mimetype): ?string {
        return array_search($mimetype, self::MIMETYPES, true) ?: null;
    }

    /**
     * The file name for a document made from a template: letter.dotx becomes letter.docx.
     */
    public static function documentName(string $name): string {
        return preg_replace_callback(
            "/\.(dot|xlt|pot)x$/i",
            static fn (array $match): string => "." . ["dot" => "doc", "xlt" => "xls", "pot" => "ppt"][strtolower($match[1])] . "x",
            $name
        );
    }

    /**
     * Turn a local file into a regular document. A file that already is one is
     * left as it is.
     */
    public static function convertFile(string $path): void {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException("Not a valid OOXML file");
        }

        try {
            $converted = self::convertTypes((string)$zip->getFromName("[Content_Types].xml"));
            if ($converted !== null && !$zip->addFromString("[Content_Types].xml", $converted)) {
                throw new \RuntimeException("Could not convert the template");
            }
        } catch (\Throwable $e) {
            $zip->unchangeAll();
            $zip->close();
            throw $e;
        }
        if (!$zip->close()) {
            throw new \RuntimeException("Could not write the document");
        }
    }

    /**
     * Change the main part's content type from template to document.
     *
     * @return string|null the new XML, or null when the main part already is a document
     */
    private static function convertTypes(string $xml): ?string {
        $libxmlErrors = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument();
            if ($xml === "" || !$dom->loadXML($xml, LIBXML_NONET)) {
                throw new \RuntimeException("Not a valid OOXML file");
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($libxmlErrors);
        }

        $isDocument = false;
        $converted = false;
        foreach ((new DOMXPath($dom))->query("//@ContentType") as $type) {
            $mimetype = preg_replace("/\.main\+xml$/", "", $type->value, 1, $isMain);
            if ($isMain === 0) {
                continue;
            }
            if (isset(self::MIMETYPES[$mimetype])) {
                $type->value = self::MIMETYPES[$mimetype] . ".main+xml";
                $converted = true;
            } elseif (in_array($mimetype, self::MIMETYPES, true)) {
                $isDocument = true;
            }
        }
        if (!$converted && !$isDocument) {
            throw new \RuntimeException("The file has no main part of a known type");
        }

        return $converted ? $dom->saveXML() : null;
    }

    /**
     * The same for a stream, so a large template is not held in memory.
     *
     * @param resource $input
     * @return resource the regular document
     */
    public static function convert($input) {
        $path = tempnam(sys_get_temp_dir(), "eotf");
        if ($path === false) {
            throw new \RuntimeException("Could not create a temporary file");
        }

        try {
            if (file_put_contents($path, $input) === false) {
                throw new \RuntimeException("Could not copy the template");
            }
            self::convertFile($path);
            $output = fopen($path, "rb");
            if ($output === false) {
                throw new \RuntimeException("Could not open the document");
            }
            return $output;
        } finally {
            // The open handle stays readable after this
            unlink($path);
        }
    }
}
