<?php

namespace App\Services;

use App\DTO\ParsedMail;
use Dom\HTMLDocument;
use League\Uri\Uri;
use WeakMap;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\IMessage;
use ZBateson\MailMimeParser\MailMimeParser;
use ZBateson\MailMimeParser\Message\IMessagePart;
use ZBateson\MailMimeParser\Message\IMimePart;

class MailParserService
{
    private const TEXT_MIME_TYPES = ['text/plain', 'text/html'];

    private const BITMAP_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    private const MULTIPART_RELATED = 'multipart/related';

    /** @var WeakMap<IMimePart, array<string, true>> */
    private WeakMap $unnamedAlternativeTypes;

    public function parse(string $raw): ParsedMail
    {
        $message = $this->parseOriginal($raw);
        [$email, $name] = $this->sender($message);

        $attachments = [];
        $files = $message->getAllAttachmentParts();
        $relatedFiles = [];
        $this->collectNamedInlineFiles($message, $files, $relatedFiles);
        // Attachment URLs use list indexes. Keep related resources after mixed and parallel files.
        array_push($files, ...$relatedFiles);
        $signature = $message->getSignaturePart();
        if ($signature && $message->getContentDisposition() !== 'attachment' && ! in_array($signature, $files, true)) {
            $files[] = $signature;
        }
        foreach ($files as $part) {
            $attachments[] = [
                'filename' => AttachmentFilename::normalize($this->text($part->getFilename())),
                'mime' => $this->text($part->getContentType('application/octet-stream')),
                'content' => (string) ($part instanceof IMimePart && $part->isMultiPart()
                    ? $part->getStream() : $part->getBinaryContentStream()),
            ];
        }

        return new ParsedMail(
            from: $email,
            subject: $this->text($message->getSubject()),
            bodyText: $this->bodyText($message),
            attachments: $attachments,
            fromName: $name,
            mayHavePreview: $this->mayHavePreview($message),
        );
    }

    /** @return array{string, ?string} */
    private function sender(IMimePart $message): array
    {
        $from = $message->getHeader('From');
        if (! $from instanceof AddressHeader) {
            return ['', null];
        }
        $name = trim($this->text($from->getPersonName()) ?? '');

        return [$this->text($from->getEmail()) ?? '', $name === '' ? null : $name];
    }

    private function text(?string $value): ?string
    {
        return $value === null ? null : str_replace("\0", '', mb_scrub($value, 'UTF-8'));
    }

    private function applyDigestDefaults(IMimePart $container): void
    {
        if (! $container->isMultiPart() || $container->getContentDisposition() === 'attachment') {
            return;
        }

        $digest = $container->getContentType() === 'multipart/digest';
        foreach ($container->getChildParts() as $part) {
            if (! $part instanceof IMimePart) {
                continue;
            }
            if ($digest && $part->getHeader('Content-Type') === null) {
                $part->setRawHeader('Content-Type', 'message/rfc822');
            } elseif ($part->isMultiPart()) {
                $this->applyDigestDefaults($part);
            }
        }
    }

    /**
     * @param  list<IMessagePart>  $files
     * @param  list<IMessagePart>  $relatedFiles
     */
    private function collectNamedInlineFiles(IMimePart $container, array &$files, array &$relatedFiles): void
    {
        if (! $container->isMultiPart() || $container->getContentDisposition() === 'attachment') {
            return;
        }
        $type = $container->getContentType();
        $isRelated = $type === self::MULTIPART_RELATED;
        $acceptsInlineFiles = $isRelated || $type === 'multipart/mixed' || $type === 'multipart/parallel';
        $rootToExclude = $isRelated ? $this->relatedRoot($container) : null;

        foreach ($container->getChildParts() as $part) {
            if ($acceptsInlineFiles && $part !== $rootToExclude && $part->getContentDisposition() === 'inline'
                && in_array($part->getContentType(), self::TEXT_MIME_TYPES, true)
                && ($part->getFilename() ?? '') !== '') {
                if ($isRelated) {
                    $relatedFiles[] = $part;
                } else {
                    $files[] = $part;
                }
            } elseif ($part instanceof IMimePart) {
                $this->collectNamedInlineFiles($part, $files, $relatedFiles);
            }
        }
    }

    private function relatedRoot(IMimePart $container): ?IMessagePart
    {
        $start = trim($container->getHeaderParameter('Content-Type', 'start') ?? '', '<>');
        if ($start === '') {
            return $container->getChild(0);
        }

        return $container->getChild(0, fn (IMessagePart $child) => trim($child->getContentId() ?? '', '<>') === $start)
            ?? $container->getChild(0);
    }

    /** @param resource|string $original */
    private function parseOriginal(mixed $original): IMessage
    {
        $message = (new MailMimeParser)->parse($original, false);
        $this->applyDigestDefaults($message);

        return $message;
    }

    /**
     * @param  resource|string  $original
     * @param  IMessage|null  $message  Reuse the parsed message for preview while the original stream is open.
     * @return array{body_text: ?string, mime_may_have_preview: bool}
     */
    public function originalBody(mixed $original, ?IMessage &$message = null): array
    {
        $message = $this->parseOriginal($original);

        return ['body_text' => $this->bodyText($message), 'mime_may_have_preview' => $this->mayHavePreview($message)];
    }

    /**
     * @param  resource|string|IMessage  $original
     * @param  list<string>|null  $plainAlternatives  Collect original text/plain alternatives when supplied.
     */
    public function htmlPreview(mixed $original, ?callable $proxy = null, ?array &$plainAlternatives = null, ?bool &$mayHavePreview = null): ?string
    {
        $message = $original instanceof IMessage ? $original : (new MailMimeParser)->parse($original, false);
        if ($mayHavePreview !== null && ! ($mayHavePreview = $this->mayHavePreview($message))) {
            return null;
        }
        $remainingImageBytes = null;
        [$hasHtml, $markup] = $this->previewPart($message, $remainingImageBytes, $proxy, $plainAlternatives);

        return $hasHtml ? $markup : null;
    }

    // Use MIME headers to check for a possible preview without rendering it at intake.
    private function mayHavePreview(IMessagePart $part, bool $relatedRoot = false): bool
    {
        $type = $this->previewType($part, $relatedRoot);
        if ($type === 'text/html' || in_array($type, self::BITMAP_TYPES, true)) {
            return true;
        }
        if ($type === null || ! str_starts_with($type, 'multipart/')) {
            return false;
        }
        if ($type === self::MULTIPART_RELATED) {
            $root = $this->relatedRoot($part);

            return $root !== null && $this->mayHavePreview($root, true);
        }

        return array_any($part->getChildParts(), fn ($child) => $this->mayHavePreview($child));
    }

    private function previewType(IMessagePart $part, bool $relatedRoot): ?string
    {
        $disposition = $part->getContentDisposition(null);
        $type = $part->getContentType();
        if ($disposition === 'attachment') {
            return null;
        }
        if (in_array($type, self::BITMAP_TYPES, true)) {
            $parent = $part->getParent();

            return $parent === null || $relatedRoot || ($disposition === 'inline' && $parent->getContentType() === 'multipart/mixed')
                ? $type : null;
        }
        if ($this->hasSeparateFilename($part, $relatedRoot)) {
            return null;
        }
        if (in_array($type, self::TEXT_MIME_TYPES, true)) {
            return $type;
        }

        return $part instanceof IMimePart && $part->isMultiPart() && str_starts_with($type, 'multipart/') && $type !== 'multipart/digest'
            ? $type : null;
    }

    /**
     * @param  array{ids: array<string,string>, locations: array<string,string>}  $images
     * @return array{bool, string} Whether the section includes HTML, and its safe markup.
     */
    private function previewPart(IMessagePart $part, ?int &$remainingImageBytes, ?callable $proxy, ?array &$plainAlternatives,
        array $images = ['ids' => [], 'locations' => []], string $base = MailHtmlPreview::MIME_BASE, bool $relatedRoot = false): array
    {
        $type = $this->previewType($part, $relatedRoot);
        if ($type === null) {
            return [false, ''];
        }
        if (in_array($type, self::BITMAP_TYPES, true)) {
            $image = $this->bitmapDataUrl($part);
            $markup = MailHtmlPreview::render('<img src="cid:picture" alt="">', ['picture' => $image], $remainingImageBytes, $proxy);

            return [$markup !== null, $markup ?? ''];
        }
        $location = $part instanceof IMimePart ? $part->getHeaderValue('Content-Location') : null;
        if ($location !== null && ($resolved = Uri::parse($location, $base)) !== null) {
            $base = (string) $resolved;
        }
        if ($type === 'text/html') {
            $markup = MailHtmlPreview::render($this->text($part->getContent()) ?? '', $images['ids'], $remainingImageBytes,
                $proxy, $images['locations'], $base);

            return [$markup !== null, $markup ?? ''];
        }
        if ($type === 'text/plain') {
            $text = $this->text($part->getContent()) ?? '';

            return [false, trim($text) === '' ? '' : '<pre>'.htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</pre>'];
        }
        if ($type === self::MULTIPART_RELATED) {
            $root = $this->relatedRoot($part);

            return $root ? $this->previewPart($root, $remainingImageBytes, $proxy, $plainAlternatives,
                $this->relatedImages($part, $root, $images, $base), $base, relatedRoot: true) : [false, ''];
        }

        $children = $part->getChildParts();
        if ($type === 'multipart/alternative') {
            $plain = '';
            foreach (array_reverse($children) as $child) {
                [$hasHtml, $markup] = $this->previewPart($child, $remainingImageBytes, $proxy, $plainAlternatives, $images, $base);
                if ($hasHtml) {
                    if ($plainAlternatives !== null) {
                        array_push($plainAlternatives, ...$this->alternativeTexts($children, $child));
                    }

                    return [true, $markup];
                }
                if ($plain === '') {
                    $plain = $markup;
                }
            }

            return [false, $plain];
        }

        $hasHtml = false;
        $sections = [];
        foreach ($children as $child) {
            [$childHasHtml, $markup] = $this->previewPart($child, $remainingImageBytes, $proxy, $plainAlternatives, $images, $base);
            $hasHtml = $hasHtml || $childHasHtml;
            if ($markup !== '') {
                $sections[] = $markup;
            }
        }

        return [$hasHtml, implode("\n", $sections)];
    }

    private function alternativeTexts(array $parts, IMessagePart $displayedPart): iterable
    {
        foreach ($parts as $part) {
            if ($part === $displayedPart) {
                continue;
            }
            $text = $this->bodyText($part, plainOnly: true);
            if (trim($text ?? '') !== '') {
                yield $text;
            }
        }
    }

    private function relatedImages(IMimePart $part, IMessagePart $root, array $images, string $base): array
    {
        foreach ($part->getChildParts() as $child) {
            if ($child === $root || ! $child instanceof IMimePart || $child->getContentDisposition() === 'attachment') {
                continue;
            }
            $id = trim($child->getContentId() ?? '', '<>');
            $location = $child->getHeaderValue('Content-Location');
            if (($id === '' && $location === null) || ($image = $this->bitmapDataUrl($child)) === null) {
                continue;
            }
            if ($id !== '') {
                $images['ids'][$id] = $image;
            }
            if ($location !== null && ($uri = Uri::parse($location, $base)) !== null) {
                $images['locations'][(string) $uri->withFragment(null)] = $image;
            }
        }

        return $images;
    }

    private function bitmapDataUrl(IMessagePart $part): ?string
    {
        $type = $part->getContentType();
        if (! in_array($type, self::BITMAP_TYPES, true)) {
            return null;
        }

        return 'data:'.$type.';base64,'.base64_encode((string) $part->getBinaryContentStream());
    }

    private function hasSeparateFilename(IMessagePart $part, bool $relatedRoot): bool
    {
        $parent = $part->getParent();
        if ($parent === null || $relatedRoot || ($part->getFilename() ?? '') === '') {
            return false;
        }
        if ($parent->getContentType() === 'multipart/signed' && $parent->getChild(0) === $part) {
            return false;
        }
        if ($parent->getContentType() !== 'multipart/alternative') {
            return true;
        }
        if ($part->getContentDisposition(null) === 'inline') {
            return false;
        }

        // With no explicit disposition, prefer a sibling that provides the same format without a filename.
        $this->unnamedAlternativeTypes ??= new WeakMap;
        if (! isset($this->unnamedAlternativeTypes[$parent])) {
            $types = [];
            foreach ($parent->getChildParts() as $other) {
                if (($other->getFilename() ?? '') === '' && $other->getContentDisposition() !== 'attachment') {
                    $types[$other->getContentType()] = true;
                }
            }
            $this->unnamedAlternativeTypes[$parent] = $types;
        }

        return isset($this->unnamedAlternativeTypes[$parent][$part->getContentType()]);
    }

    private function bodyText(IMessagePart $part, bool $plainOnly = false, bool $relatedRoot = false): ?string
    {
        if ($part->getContentDisposition() === 'attachment') {
            return null;
        }
        $type = $part->getContentType();
        if ($plainOnly && $type === 'multipart/digest') {
            return null;
        }
        if (($plainOnly || in_array($type, self::TEXT_MIME_TYPES, true)) && $this->hasSeparateFilename($part, $relatedRoot)) {
            return null;
        }
        if ($type === 'text/plain') {
            return $this->text($part->getContent());
        }
        if (! $plainOnly && $type === 'text/html') {
            $html = $this->text($part->getContent());

            return $html === null || $html === '' ? null : self::readableHtml($html);
        }
        if (! $part instanceof IMimePart || ! $part->isMultiPart() || ($plainOnly && ! str_starts_with($type, 'multipart/'))) {
            return null;
        }

        if ($type === self::MULTIPART_RELATED) {
            $root = $this->relatedRoot($part);

            return $root ? $this->bodyText($root, $plainOnly, relatedRoot: true) : null;
        }

        $sections = [];
        foreach ($part->getChildParts() as $child) {
            $body = $this->bodyText($child, $plainOnly);
            if (trim($body ?? '') === '') {
                continue;
            }
            if (! $plainOnly && $type === 'multipart/alternative' && $child->getContentType() === 'text/plain') {
                return $body;
            }
            $sections[] = $body;
        }
        if (! $plainOnly && $type === 'multipart/alternative') {
            return array_pop($sections);
        }

        return $sections === [] ? null : implode("\n", $sections);
    }

    public static function readableHtml(string $html): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        foreach ($document->querySelectorAll('head, script, style, template, noscript') as $node) {
            $node->remove();
        }
        foreach ($document->querySelectorAll('img[alt]') as $image) {
            $image->replaceWith($document->createTextNode($image->getAttribute('alt')));
        }
        foreach ($document->querySelectorAll('a[href]') as $link) {
            $url = trim($link->getAttribute('href'));
            if (! preg_match('~\Ahttps?://[^\s\\\\]+\z~iD', $url) || ! parse_url($url, PHP_URL_HOST)) {
                continue;
            }
            $label = trim($link->textContent);
            if (! str_contains($label, $url)) {
                $link->append($document->createTextNode($label === '' ? $url : ' ('.$url.')'));
            }
        }
        foreach ($document->querySelectorAll('td, th') as $cell) {
            $cell->after($document->createTextNode(' '));
        }
        foreach ($document->querySelectorAll('br, p, div, li, tr, h1, h2, h3, h4, h5, h6, blockquote') as $node) {
            $node->before($document->createTextNode("\n"));
            $node->after($document->createTextNode("\n"));
        }

        $text = preg_replace('/[ \t\x{a0}]+/u', ' ', $document->documentElement->textContent);

        return trim(preg_replace('/[ \t]*\R(?:[ \t]*\R)*[ \t]*/u', "\n", $text));
    }
}
