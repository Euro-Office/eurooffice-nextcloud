<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice;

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
     * Turn a local file into a regular document. Files that are not OOXML
     * templates are left as they are.
     */
    public static function convertFile(string $path): void {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException("Not a valid OOXML file");
        }

        $types = $zip->getFromName("[Content_Types].xml");
        if ($types === false) {
            $zip->close();
            throw new \RuntimeException("Not a valid OOXML file");
        }

        $converted = $types;
        foreach (self::MIMETYPES as $template => $document) {
            $converted = str_replace($template . ".main+xml", $document . ".main+xml", $converted);
        }
        if ($converted !== $types && !$zip->addFromString("[Content_Types].xml", $converted)) {
            $zip->unchangeAll();
            $zip->close();
            throw new \RuntimeException("Could not convert the template");
        }
        if (!$zip->close()) {
            throw new \RuntimeException("Could not write the document");
        }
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
