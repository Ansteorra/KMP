<?php
declare(strict_types=1);

namespace App\Services;

use Cake\Log\Log;
use Exception;
use finfo;
use GdImage;

/**
 * Converts uploaded image files to PDF format for consistent document storage.
 *
 * Uses GD extension for image processing. Supports JPEG, PNG, GIF, BMP, WEBP formats.
 * Maintains aspect ratio and fits images to standard page sizes (Letter, A4).
 *
 * @see \App\Services\ServiceResult Standard service result pattern
 */
class ImageToPdfConversionService
{
    private const PDF_POINTS_PER_INCH = 72;

    private const PDF_RASTER_DPI = 150;

    private const PDF_JPEG_QUALITY = 80;

    /**
     * Supported image formats
     *
     * Note: WEBP support depends on GD library compilation options
     */
    private const SUPPORTED_FORMATS = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'wbmp'];
    private const MAX_IMAGE_MEGAPIXELS = 20;
    private const MAX_IMAGE_LONG_EDGE = 2000;

    /**
     * Convert an image file to PDF format
     *
     * @param string $imagePath Full path to the source image file
     * @param string $outputPath Full path where the PDF should be saved
     * @param string $pageSize Page size: 'letter' or 'a4' (default: letter)
     * @param string|null $previewPath Reference that will receive the path to a generated JPEG preview
     * @return \App\Services\ServiceResult Success/failure with optional error message
     */
    public function convertImageToPdf(
        string $imagePath,
        string $outputPath,
        string $pageSize = 'letter',
        ?string &$previewPath = null,
    ): ServiceResult {
        // Check if GD extension is available
        if (!extension_loaded('gd')) {
            return new ServiceResult(false, 'GD extension is not available for image processing');
        }

        $previewPath = null;

        // Validate and get image info
        $imageInfo = $this->validateAndGetImageInfo($imagePath, false);
        if (!$imageInfo['success']) {
            return new ServiceResult(false, $imageInfo['error']);
        }

        $width = $imageInfo['width'];
        $height = $imageInfo['height'];
        $type = $imageInfo['type'];

        // Load the image based on type
        $image = $this->loadImage($imagePath, $type);
        if ($image === false) {
            return new ServiceResult(false, 'Failed to load image file');
        }
        $image = $this->downscaleImageIfNeeded($image);
        $width = imagesx($image);
        $height = imagesy($image);

        $orientation = $this->determinePageOrientation($width, $height);
        [$pageWidth, $pageHeight] = $this->getPageDimensions($pageSize, $orientation);

        try {
            // Create PDF using simple format (since FPDF may not be installed)
            $result = $this->createSimplePdf(
                $image,
                $width,
                $height,
                $outputPath,
                $pageWidth,
                $pageHeight,
                $previewPath,
            );
            unset($image);

            return $result;
        } catch (Exception $e) {
            unset($image);
            Log::error('PDF conversion error: ');

            return new ServiceResult(false, 'Unable to process every file. Check the file types and size limits.');
        }
    }

    /**
     * Convert multiple image files into a single multi-page PDF
     *
     * @param array $imagePaths Array of full paths to source image files
     * @param string $outputPath Full path where the PDF should be saved
     * @param string $pageSize Page size: 'letter' or 'a4' (default: letter)
     * @param string|null $previewPath Reference that will receive the path to a generated JPEG preview for the first page
     * @return \App\Services\ServiceResult Success/failure with optional error message
     */
    public function convertMultipleImagesToPdf(
        array $imagePaths,
        string $outputPath,
        string $pageSize = 'letter',
        ?string &$previewPath = null,
    ): ServiceResult {
        if (empty($imagePaths)) {
            return new ServiceResult(false, 'No images provided');
        }

        // Check if GD extension is available
        if (!extension_loaded('gd')) {
            return new ServiceResult(false, 'GD extension is not available for image processing');
        }

        $jpegDataArray = [];
        $firstPageJpegData = null;

        try {
            // Process each image
            foreach ($imagePaths as $imagePath) {
                // Validate and get image info (throws exception on failure)
                $imageInfo = $this->validateAndGetImageInfo($imagePath, true);

                $width = $imageInfo['width'];
                $height = $imageInfo['height'];
                $type = $imageInfo['type'];

                // Load the image
                $image = $this->loadImage($imagePath, $type);
                if ($image === false) {
                    throw new Exception("Failed to load image: $imagePath");
                }
                $image = $this->downscaleImageIfNeeded($image);
                $width = imagesx($image);
                $height = imagesy($image);

                $orientation = $this->determinePageOrientation($width, $height);
                [$pageWidth, $pageHeight] = $this->getPageDimensions($pageSize, $orientation);

                // Process image (resize and convert to grayscale)
                $result = $this->processImageForPdf($image, $width, $height, $pageWidth, $pageHeight);
                if (!$result['success']) {
                    throw new Exception($result['error']);
                }

                $result['page_width'] = $pageWidth;
                $result['page_height'] = $pageHeight;
                $jpegDataArray[] = [
                    'data' => $result['jpeg_data'],
                    'size' => $result['jpeg_size'],
                    'jpeg_width' => $result['jpeg_width'], // Actual JPEG pixel dimensions
                    'jpeg_height' => $result['jpeg_height'],
                    'display_width' => $result['display_width'], // Display size in points
                    'display_height' => $result['display_height'],
                    'page_width' => $result['page_width'],
                    'page_height' => $result['page_height'],
                ];

                if ($firstPageJpegData === null) {
                    $firstPageJpegData = $result['jpeg_data'];
                }
                unset($image);
            }

            // Create multi-page PDF with per-page dimensions
            $pdf = $this->buildMultiPagePdfStructure($jpegDataArray);

            // Write PDF file
            if (file_put_contents($outputPath, $pdf) === false) {
                throw new Exception('Failed to write PDF file');
            }

            $previewPath = $this->createPreviewFromJpegData($firstPageJpegData);

            return new ServiceResult(true, 'Images successfully converted to multi-page PDF', $outputPath);
        } catch (Exception $e) {
            unset($image);

            $previewPath = $this->createPreviewFromJpegData($firstPageJpegData);

            Log::error('Multi-image PDF conversion error: ');

            return new ServiceResult(false, 'Unable to process every file. Check the file types and size limits.');
        }
    }

    /**
     * Persist first-page JPEG data into a temporary preview file.
     *
     * @param string|null $jpegData Binary JPEG data or null when unavailable
     * @return string|null Path to temporary preview file (caller responsible for cleanup)
     */
    private function createPreviewFromJpegData(?string $jpegData): ?string
    {
        if ($jpegData === null) {
            return null;
        }

        $previewTemp = tempnam(sys_get_temp_dir(), 'waiver_preview_multi_');
        if ($previewTemp === false) {
            return null;
        }

        $previewTarget = $previewTemp . '.jpg';
        rename($previewTemp, $previewTarget);

        if (file_put_contents($previewTarget, $jpegData) !== false) {
            return $previewTarget;
        }

        unlink($previewTarget);

        return null;
    }

    /**
     * Validate and get information about an image file
     *
     * Performs comprehensive validation including:
     * - File existence check
     * - Image format detection
     * - Format support verification
     * - Debug file saving on failure
     *
     * @param string $imagePath Path to image file
     * @param bool $throwException If true, throws exception on failure; if false, returns error in array
     * @return array{success: bool, width?: int, height?: int, type?: int, error?: string}
     * @throws \Exception if validation fails and $throwException is true
     */
    private function validateAndGetImageInfo(string $imagePath, bool $throwException = false): array
    {
        // Validate input file exists
        if (!file_exists($imagePath)) {
            $error = "Image file not found: $imagePath";
            if ($throwException) {
                throw new Exception($error);
            }

            return ['success' => false, 'error' => $error];
        }

        // Get image info
        $imageInfo = getimagesize($imagePath);
        if ($imageInfo === false) {
            $fileContent = (string)file_get_contents($imagePath, false, null, 0, 1024);
            Log::error('image.invalid', ['event' => 'image.invalid', 'file_size' => filesize($imagePath)]);

            if (strpos($fileContent, '<svg') !== false || strpos($fileContent, '<?xml') !== false) {
                $error = 'SVG files are not supported. Please upload '
                    . 'raster images only (JPEG, PNG, GIF, BMP, WEBP, WBMP)';
            } else {
                $error = 'Unable to read image file. Supported formats: '
                    . 'JPEG, PNG, GIF, BMP, WEBP, WBMP (raster images only)';
            }

            if ($throwException) {
                throw new Exception($error);
            }

            return ['success' => false, 'error' => $error];
        }

        [$width, $height, $type] = $imageInfo;
        $megapixels = $width * $height / 1000000;
        if ($megapixels > self::MAX_IMAGE_MEGAPIXELS) {
            $error = sprintf(
                'Image is too large (%0.1f megapixels). Please upload an image no larger than %d megapixels.',
                $megapixels,
                self::MAX_IMAGE_MEGAPIXELS,
            );
            if ($throwException) {
                throw new Exception($error);
            }

            return ['success' => false, 'error' => $error];
        }

        // Build list of supported IMAGETYPE constants
        $supportedTypes = [
            IMAGETYPE_JPEG,
            IMAGETYPE_PNG,
            IMAGETYPE_GIF,
            IMAGETYPE_BMP,
            IMAGETYPE_WBMP,
        ];

        // Add optional formats if available in this PHP build
        if (defined('IMAGETYPE_WEBP')) {
            $supportedTypes[] = IMAGETYPE_WEBP;
        }

        // Validate image type
        if (!in_array($type, $supportedTypes)) {
            $error = 'Unsupported image format. Supported formats: JPEG, PNG, GIF, BMP, WEBP, WBMP';
            if ($throwException) {
                throw new Exception($error);
            }

            return ['success' => false, 'error' => $error];
        }

        return [
            'success' => true,
            'width' => $width,
            'height' => $height,
            'type' => $type,
        ];
    }

    /**
     * Load an image from file based on its type
     *
     * @param string $path Path to image
     * @param int $type Image type constant
     * @return \GdImage|false Image resource or false on failure
     */
    private function loadImage(string $path, int $type): GdImage|false
    {
        // Handle basic formats with match
        $image = match ($type) {
            IMAGETYPE_JPEG => imagecreatefromjpeg($path),
            IMAGETYPE_PNG => imagecreatefrompng($path),
            IMAGETYPE_GIF => imagecreatefromgif($path),
            IMAGETYPE_BMP => imagecreatefrombmp($path),
            IMAGETYPE_WBMP => imagecreatefromwbmp($path),
            default => false,
        };

        // Return if we got an image from the match
        if ($image !== false) {
            return $image;
        }

        // Handle optional formats that may not be defined in all PHP builds
        if (defined('IMAGETYPE_WEBP') && $type === IMAGETYPE_WEBP) {
            return imagecreatefromwebp($path);
        }

        return false;
    }

    /**
     * Downscale decoded images before expensive filtering/PDF work.
     *
     * @param \GdImage $image Source image
     * @return \GdImage Original or downscaled image
     */
    private function downscaleImageIfNeeded(GdImage $image): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $longEdge = max($width, $height);
        if ($longEdge <= self::MAX_IMAGE_LONG_EDGE) {
            return $image;
        }

        $scale = self::MAX_IMAGE_LONG_EDGE / $longEdge;
        $scaledWidth = max(1, (int)round($width * $scale));
        $scaledHeight = max(1, (int)round($height * $scale));
        $scaledImage = imagescale($image, $scaledWidth, $scaledHeight);
        if ($scaledImage === false) {
            return $image;
        }

        unset($image);

        return $scaledImage;
    }

    /**
     * Create a simple PDF with embedded JPEG
     *
     * Creates a basic PDF structure with the image embedded as JPEG.
     * This is a minimal implementation that works without external libraries.
     *
     * @param \GdImage $image GD image resource
     * @param int $width Image width
     * @param int $height Image height
     * @param string $outputPath Output PDF path
     * @param int $pageWidth Page width in points
     * @param int $pageHeight Page height in points
     * @param string|null $previewPath Output parameter that receives a temporary JPEG path
     * @return \App\Services\ServiceResult
     */
    private function createSimplePdf(
        GdImage $image,
        int $width,
        int $height,
        string $outputPath,
        int $pageWidth,
        int $pageHeight,
        ?string &$previewPath = null,
    ): ServiceResult {
        $previewPath = null;
        [$displayWidth, $displayHeight] = $this->calculateFitDimensions(
            $width,
            $height,
            $pageWidth,
            $pageHeight,
        );
        [$rasterWidth, $rasterHeight] = $this->calculateRasterDimensions(
            $displayWidth,
            $displayHeight,
            $width,
            $height,
        );

        // Keep PDF placement in points while storing enough pixels for 150 DPI.
        $resizedImage = imagecreatetruecolor($rasterWidth, $rasterHeight);
        if ($resizedImage === false) {
            return new ServiceResult(false, 'Failed to create resized image');
        }

        // Fill with white background
        $white = imagecolorallocate($resizedImage, 255, 255, 255);
        imagefill($resizedImage, 0, 0, $white);

        // Resize the original image to fit
        if (
            !imagecopyresampled(
                $resizedImage,
                $image,
                0,
                0,
                0,
                0,
                $rasterWidth,
                $rasterHeight,
                $width,
                $height,
            )
        ) {
            unset($resizedImage);

            return new ServiceResult(false, 'Failed to resize image');
        }

        // Convert to grayscale (black and white)
        if (!imagefilter($resizedImage, IMG_FILTER_GRAYSCALE)) {
            unset($resizedImage);

            return new ServiceResult(false, 'Failed to convert to grayscale');
        }

        // Increase contrast for better black and white effect
        imagefilter($resizedImage, IMG_FILTER_CONTRAST, -30);

        // Create a temporary JPEG file with the processed image
        $tempJpeg = tempnam(sys_get_temp_dir(), 'img2pdf_') . '.jpg';

        if (!imagejpeg($resizedImage, $tempJpeg, self::PDF_JPEG_QUALITY)) {
            unset($resizedImage);

            return new ServiceResult(false, 'Failed to create temporary JPEG file');
        }

        unset($resizedImage);

        $previewCopy = tempnam(sys_get_temp_dir(), 'waiver_preview_');
        if ($previewCopy !== false) {
            $previewCopyJpg = $previewCopy . '.jpg';
            rename($previewCopy, $previewCopyJpg);
            if (copy($tempJpeg, $previewCopyJpg)) {
                $previewPath = $previewCopyJpg;
            } else {
                unlink($previewCopyJpg);
            }
        }

        // Read JPEG data
        $jpegData = file_get_contents($tempJpeg);
        $jpegSize = filesize($tempJpeg);

        $jpegWidth = $rasterWidth;
        $jpegHeight = $rasterHeight;
        unlink($tempJpeg);

        // Create minimal PDF structure
        // Pass JPEG pixel dimensions for XObject, and fitted dimensions for display size
        $pdf = $this->buildPdfStructure(
            $jpegData,
            $jpegSize,
            $jpegWidth,
            $jpegHeight,
            $displayWidth,
            $displayHeight,
            $pageWidth,
            $pageHeight,
        );

        // Write PDF file
        if (file_put_contents($outputPath, $pdf) === false) {
            return new ServiceResult(false, 'Failed to write PDF file');
        }

        return new ServiceResult(true, 'Image successfully converted to PDF', $outputPath);
    }

    /**
     * Get page dimensions based on size name
     *
     * @param string $pageSize Page size name
     * @return string "portrait" or "landscape" based on image aspect ratio
     */
    private function determinePageOrientation(int $width, int $height): string
    {
        if ($height <= 0) {
            return 'portrait';
        }

        $ratio = $width / $height;

        if ($ratio >= 1.15) {
            return 'landscape';
        }

        return 'portrait';
    }

    /**
     * Get page dimensions.
     *
     * @param string $pageSize
     * @param string $orientation
     * @return array
     */
    private function getPageDimensions(string $pageSize, string $orientation = 'portrait'): array
    {
        [$width, $height] = match (strtolower($pageSize)) {
            'a4' => [595, 842], // A4 in points (210 x 297 mm)
            'letter' => [612, 792], // US Letter in points (8.5 x 11 in)
            default => [612, 792],
        };

        if ($orientation === 'landscape') {
            return [$height, $width];
        }

        return [$width, $height];
    }

    /**
     * Calculate dimensions to fit image on page while maintaining aspect ratio
     *
     * @param int $imgWidth Image width
     * @param int $imgHeight Image height
     * @param int $pageWidth Page width
     * @param int $pageHeight Page height
     * @return array [fitted width, fitted height]
     */
    private function calculateFitDimensions(int $imgWidth, int $imgHeight, int $pageWidth, int $pageHeight): array
    {
        $margin = 36; // 0.5 inch margin in points
        $maxWidth = $pageWidth - ($margin * 2);
        $maxHeight = $pageHeight - ($margin * 2);

        $ratio = min($maxWidth / $imgWidth, $maxHeight / $imgHeight);

        $fittedWidth = (int)($imgWidth * $ratio);
        $fittedHeight = (int)($imgHeight * $ratio);

        return [$fittedWidth, $fittedHeight];
    }

    /**
     * Convert PDF display dimensions in points to stored raster dimensions.
     *
     * Smaller source images are not enlarged because upscaling adds no detail.
     *
     * @param int $displayWidth Display width in PDF points
     * @param int $displayHeight Display height in PDF points
     * @param int $sourceWidth Source image width in pixels
     * @param int $sourceHeight Source image height in pixels
     * @return array [raster width, raster height]
     */
    private function calculateRasterDimensions(
        int $displayWidth,
        int $displayHeight,
        int $sourceWidth,
        int $sourceHeight,
    ): array {
        $scale = self::PDF_RASTER_DPI / self::PDF_POINTS_PER_INCH;
        $targetWidth = max(1, (int)round($displayWidth * $scale));
        $targetHeight = max(1, (int)round($displayHeight * $scale));

        return [
            min($sourceWidth, $targetWidth),
            min($sourceHeight, $targetHeight),
        ];
    }

    /**
     * Build minimal PDF structure with embedded JPEG
     *
     * @param string $jpegData JPEG binary data
     * @param int $jpegSize JPEG file size
     * @param int $jpegWidth Actual JPEG pixel width (for XObject)
     * @param int $jpegHeight Actual JPEG pixel height (for XObject)
     * @param int $displayWidth Display width in points (for transformation matrix)
     * @param int $displayHeight Display height in points (for transformation matrix)
     * @param int $pageWidth Page width
     * @param int $pageHeight Page height
     * @return string PDF content
     */
    private function buildPdfStructure(
        string $jpegData,
        int $jpegSize,
        int $jpegWidth,
        int $jpegHeight,
        int $displayWidth,
        int $displayHeight,
        int $pageWidth,
        int $pageHeight,
    ): string {
        // Calculate position to center image based on display dimensions
        $x = ($pageWidth - $displayWidth) / 2;
        $y = ($pageHeight - $displayHeight) / 2;

        // Build PDF objects
        $objects = [];

        // Object 1: Catalog
        $objects[1] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";

        // Object 2: Pages
        $objects[2] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";

        // Object 3: Page
        $objects[3] = "3 0 obj\n<< /Type /Page /Parent 2 0 R "
            . '/Resources << /XObject << /Im1 4 0 R >> >> '
            . "/MediaBox [0 0 $pageWidth $pageHeight] "
            . "/Contents 5 0 R >>\nendobj\n";

        // Object 4: Image (using DeviceRGB since GD saves grayscale images as RGB JPEGs)
        // Width/Height should match actual JPEG pixel dimensions
        $objects[4] = "4 0 obj\n<< /Type /XObject "
            . "/Subtype /Image /Width $jpegWidth "
            . "/Height $jpegHeight /ColorSpace /DeviceRGB "
            . '/BitsPerComponent 8 /Filter /DCTDecode '
            . "/Length $jpegSize >>\nstream\n"
            . $jpegData . "\nendstream\nendobj\n";

        // Object 5: Content stream
        // In PDF, images are 1x1 unit squares that need to be scaled and positioned
        // Transformation matrix [a b c d e f] where:
        // a = horizontal scaling (display width), d = vertical scaling (display height)
        // e = horizontal position, f = vertical position
        $stream = "q\n$displayWidth 0 0 $displayHeight $x $y cm\n/Im1 Do\nQ\n";
        $streamLength = strlen($stream);
        $objects[5] = "5 0 obj\n<< /Length $streamLength >>\nstream\n$stream\nendstream\nendobj\n";

        // Sort objects by key to ensure they're written in numerical order
        ksort($objects);

        // Build cross-reference table
        $xref = "xref\n0 6\n0000000000 65535 f \n";
        $offset = strlen("%PDF-1.4\n");

        for ($i = 1; $i <= 5; $i++) {
            $xref .= sprintf("%010d 00000 n \n", $offset);
            $offset += strlen($objects[$i]);
        }

        // Build trailer
        $trailer = "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$offset\n%%EOF\n";

        // Assemble PDF
        return "%PDF-1.4\n" . implode('', $objects) . $xref . $trailer;
    }

    /**
     * Process image for PDF (resize and convert to grayscale)
     *
     * @param \GdImage $image GD image resource
     * @param int $width Original width
     * @param int $height Original height
     * @param int $pageWidth Page width in points
     * @param int $pageHeight Page height in points
     * @return array Result with jpeg_data, jpeg_size, width, height
     */
    private function processImageForPdf(GdImage $image, int $width, int $height, int $pageWidth, int $pageHeight): array
    {
        // Get actual dimensions from the image resource
        $actualWidth = imagesx($image);
        $actualHeight = imagesy($image);

        [$displayWidth, $displayHeight] = $this->calculateFitDimensions(
            $actualWidth,
            $actualHeight,
            $pageWidth,
            $pageHeight,
        );
        [$rasterWidth, $rasterHeight] = $this->calculateRasterDimensions(
            $displayWidth,
            $displayHeight,
            $actualWidth,
            $actualHeight,
        );

        // Keep PDF placement in points while storing enough pixels for 150 DPI.
        $resizedImage = imagecreatetruecolor($rasterWidth, $rasterHeight);
        if ($resizedImage === false) {
            return ['success' => false, 'error' => 'Failed to create resized image'];
        }

        // Fill with white background
        $white = imagecolorallocate($resizedImage, 255, 255, 255);
        imagefill($resizedImage, 0, 0, $white);

        // Resize the original image to fit - use ACTUAL resource dimensions
        if (
            !imagecopyresampled(
                $resizedImage,
                $image,
                0,
                0,
                0,
                0,
                $rasterWidth,
                $rasterHeight,
                $actualWidth,
                $actualHeight,
            )
        ) {
            unset($resizedImage);

            return ['success' => false, 'error' => 'Failed to resize image'];
        }

        // Convert to grayscale (black and white)
        if (!imagefilter($resizedImage, IMG_FILTER_GRAYSCALE)) {
            unset($resizedImage);

            return ['success' => false, 'error' => 'Failed to convert to grayscale'];
        }

        // Increase contrast for better black and white effect
        imagefilter($resizedImage, IMG_FILTER_CONTRAST, -30);

        // Create temporary JPEG
        $tempJpeg = tempnam(sys_get_temp_dir(), 'waiver_') . '.jpg';
        if (!imagejpeg($resizedImage, $tempJpeg, self::PDF_JPEG_QUALITY)) {
            unset($resizedImage);

            return ['success' => false, 'error' => 'Failed to create JPEG'];
        }

        $jpegData = file_get_contents($tempJpeg);
        $jpegSize = filesize($tempJpeg);

        $jpegWidth = $rasterWidth;
        $jpegHeight = $rasterHeight;

        unlink($tempJpeg);
        unset($resizedImage);

        return [
            'success' => true,
            'jpeg_data' => $jpegData,
            'jpeg_size' => $jpegSize,
            'jpeg_width' => $jpegWidth, // Actual JPEG pixel dimensions
            'jpeg_height' => $jpegHeight,
            'display_width' => $displayWidth, // Intended display size in points
            'display_height' => $displayHeight,
        ];
    }

    /**
     * Build multi-page PDF structure
     *
     * @param array $jpegDataArray Array of page data (with per-page width/height)
     * @return string PDF content
     */
    private function buildMultiPagePdfStructure(array $jpegDataArray): string
    {
        $numPages = count($jpegDataArray);
        $objects = [];
        $objNum = 1;

        // Object 1: Catalog
        $objects[1] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
        $objNum++;

        // Object 2: Pages (will be built after we know all page object numbers)
        $pageObjectNumbers = [];
        $objNum++; // Reserve for pages object

        // Create objects for each page
        $imageObjects = [];
        $contentObjects = [];

        foreach ($jpegDataArray as $pageData) {
            $pageNum = $objNum++;
            $imageNum = $objNum++;
            $contentNum = $objNum++;

            $pageObjectNumbers[] = "$pageNum 0 R";
            $imageObjects[$pageNum] = $imageNum;
            $contentObjects[$pageNum] = $contentNum;

            $pageWidth = $pageData['page_width'];
            $pageHeight = $pageData['page_height'];
            // Calculate position to center image using display dimensions
            $x = ($pageWidth - $pageData['display_width']) / 2;
            $y = ($pageHeight - $pageData['display_height']) / 2;

            // Page object
            $objects[$pageNum] = "$pageNum 0 obj\n"
                . '<< /Type /Page /Parent 2 0 R '
                . '/Resources << /XObject '
                . "<< /Im$pageNum $imageNum 0 R >> >> "
                . "/MediaBox [0 0 $pageWidth $pageHeight] "
                . "/Contents $contentNum 0 R >>\n"
                . "endobj\n";

            // Image object (using DeviceRGB since GD saves grayscale images as RGB JPEGs)
            // Width/Height should match actual JPEG pixel dimensions, not display dimensions
            $jpgW = $pageData['jpeg_width'];
            $jpgH = $pageData['jpeg_height'];
            $jpgLen = $pageData['size'];
            $jpgData = $pageData['data'];
            $objects[$imageNum] = "$imageNum 0 obj\n"
                . '<< /Type /XObject /Subtype /Image '
                . "/Width $jpgW /Height $jpgH "
                . '/ColorSpace /DeviceRGB '
                . '/BitsPerComponent 8 '
                . '/Filter /DCTDecode '
                . "/Length $jpgLen >>\nstream\n"
                . $jpgData . "\nendstream\nendobj\n";

            // Content stream
            // In PDF, images are 1x1 unit squares that need to be scaled and positioned
            // Transformation matrix: a = horizontal scaling (display width), d = vertical scaling (display height)
            $stream = "q\n{$pageData['display_width']} 0 0 {$pageData['display_height']} $x $y cm\n/Im$pageNum Do\nQ\n";
            $streamLength = strlen($stream);

            $objects[$contentNum] = "$contentNum 0 obj\n"
                . "<< /Length $streamLength >>\nstream\n"
                . $stream . "endstream\nendobj\n";
        }

        // Now create the Pages object with all page references
        $pagesKids = implode(' ', $pageObjectNumbers);
        $objects[2] = "2 0 obj\n<< /Type /Pages /Kids [$pagesKids] /Count $numPages >>\nendobj\n";

        // Sort objects by key to ensure they're written in numerical order
        ksort($objects);

        // Build cross-reference table
        $xref = "xref\n0 " . $objNum . "\n0000000000 65535 f \n";
        $offset = strlen("%PDF-1.4\n");

        for ($i = 1; $i < $objNum; $i++) {
            $xref .= sprintf("%010d 00000 n \n", $offset);
            $offset += strlen($objects[$i]);
        }

        // Build trailer
        $trailer = "trailer\n<< /Size $objNum /Root 1 0 R >>\nstartxref\n$offset\n%%EOF\n";

        // Assemble PDF
        return "%PDF-1.4\n" . implode('', $objects) . $xref . $trailer;
    }

    /** Validate and re-encode optional browser previews before storing them as images. */
    public function saveClientThumbnail(string $dataUri, string $path): bool
    {
        if (strlen($dataUri) > 1400000 || !preg_match('~^data:image/(?:png|jpeg);base64,~', $dataUri)) {
            return false;
        }
        $bytes = base64_decode(explode(',', $dataUri, 2)[1], true);
        if ($bytes === false || strlen($bytes) > 1048576) {
            return false;
        }
        set_error_handler(static fn(): bool => true);
        try {
            $info = getimagesizefromstring($bytes);
        } finally {
            restore_error_handler();
        }
        if (
            $info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)
            || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 1048576
        ) {
            return false;
        }
        set_error_handler(static fn(): bool => true);
        try {
            $image = imagecreatefromstring($bytes);
        } finally {
            restore_error_handler();
        }
        if ($image === false) {
            return false;
        }
        try {
            return imagepng($image, $path);
        } finally {
            unset($image);
        }
    }

    /**
     * Process mixed uploads (images and PDFs) into a single PDF document.
     *
     * Images are converted to PDF pages, then all PDFs are merged together.
     * Files are processed in the order provided.
     *
     * @param array $fileInfos Array of file info arrays with keys: 'path', 'original_name', 'mime_type'
     * @param string $outputPath Full path where the merged PDF should be saved
     * @param string $pageSize Page size for image conversion: 'letter' or 'a4'
     * @param string|null $previewPath Reference that will receive the path to a preview image
     * @return \App\Services\ServiceResult Success with page count, or failure with error
     */
    public function convertMixedToPdf(
        array $fileInfos,
        string $outputPath,
        string $pageSize = 'letter',
        ?string &$previewPath = null,
    ): ServiceResult {
        if (empty($fileInfos)) {
            return new ServiceResult(false, 'No files provided');
        }

        $pdfService = new PdfProcessingService();
        $pdfPaths = [];
        $tempFiles = [];
        $previewPath = null;
        $firstImagePath = null; // Track first image for thumbnail generation

        try {
            // Separate files by type and convert images to PDFs
            foreach ($fileInfos as $fileInfo) {
                // Support both array format and legacy string path format
                if (is_string($fileInfo)) {
                    $filePath = $fileInfo;
                    $originalName = basename($filePath);
                    $mimeType = '';
                } else {
                    $filePath = $fileInfo['path'] ?? '';
                    $originalName = $fileInfo['original_name'] ?? basename($filePath);
                    $mimeType = $fileInfo['mime_type'] ?? '';
                }

                if (!file_exists($filePath)) {
                    throw new Exception('An uploaded file is unavailable.');
                }

                // Client filenames and MIME declarations do not establish file type.
                $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($filePath);
                $isPdf = $mimeType === 'application/pdf';

                if ($isPdf) {
                    // It's a PDF - track path and original name for error reporting
                    $pdfPaths[] = ['path' => $filePath, 'name' => $originalName];
                } elseif (is_string($mimeType) && $this->isImageMimeType($mimeType)) {
                    // Track first image for thumbnail (only if no files processed yet)
                    if ($firstImagePath === null && empty($pdfPaths)) {
                        $firstImagePath = $filePath;
                    }

                    // It's an image - convert to PDF
                    $tempPdf = tempnam(sys_get_temp_dir(), 'waiver_img_pdf_');
                    if ($tempPdf === false) {
                        throw new Exception('Failed to create temp file for image conversion');
                    }
                    $tempPdfPath = $tempPdf . '.pdf';
                    rename($tempPdf, $tempPdfPath);
                    $tempFiles[] = $tempPdfPath;

                    $result = $this->convertImageToPdf($filePath, $tempPdfPath, $pageSize);
                    if (!$result->success) {
                        throw new Exception("Failed to convert image: {$result->reason}");
                    }
                    // Track converted image with original name
                    $pdfPaths[] = ['path' => $tempPdfPath, 'name' => $originalName];
                } else {
                    throw new Exception('An uploaded file type is not supported.');
                }
            }

            if (empty($pdfPaths)) {
                return new ServiceResult(false, 'No valid files to process');
            }

            // Merge all PDFs into one
            $mergeResult = $pdfService->mergePdfs($pdfPaths, $outputPath);
            if (!$mergeResult->success) {
                throw new Exception("Failed to merge PDFs: {$mergeResult->reason}");
            }

            // Generate thumbnail - use first image if available, otherwise PDF placeholder
            if ($firstImagePath !== null) {
                // Generate thumbnail from the first image (better quality)
                $previewPath = $this->generateThumbnailFromImage($firstImagePath);
            } else {
                // First file was a PDF - generate placeholder thumbnail
                $thumbnailTemp = tempnam(sys_get_temp_dir(), 'waiver_thumb_');
                if ($thumbnailTemp !== false) {
                    $thumbnailPath = $thumbnailTemp . '.png';
                    rename($thumbnailTemp, $thumbnailPath);

                    $thumbResult = $pdfService->generateThumbnail($outputPath, $thumbnailPath);
                    if ($thumbResult->success) {
                        $previewPath = $thumbnailPath;
                    } else {
                        unlink($thumbnailPath);
                    }
                }
            }

            $pageCount = $mergeResult->data['page_count'] ?? 0;

            return new ServiceResult(true, "Successfully created PDF with {$pageCount} page(s)", [
                'page_count' => $pageCount,
                'output_path' => $outputPath,
                'first_file_is_image' => $firstImagePath !== null,
                'skipped_files' => $mergeResult->data['skipped_files'] ?? [],
            ]);
        } catch (Exception $e) {
            // Reasons are fixed service messages (no client filenames). These keys pass LogPrivacy.
            Log::error('pdf.conversion_failed', [
                'event' => 'pdf.conversion_failed',
                'error_class' => $e::class,
                'failure_reason' => $e->getMessage(),
                'count' => count($fileInfos),
            ]);
            if (is_file($outputPath)) {
                unlink($outputPath);
            }

            return new ServiceResult(false, 'Unable to process every file. Check the file types and size limits.');
        } finally {
            // Clean up temporary files
            foreach ($tempFiles as $tempFile) {
                if (file_exists($tempFile)) {
                    unlink($tempFile);
                }
            }
        }
    }

    /**
     * Check if a file is a supported image format
     *
     * @param string $filePath Path to the file
     * @return bool True if file is a supported image
     */
    public function isSupportedImage(string $filePath): bool
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        return in_array($extension, self::SUPPORTED_FORMATS, true);
    }

    /**
     * Generate a thumbnail from an image file
     *
     * @param string $imagePath Path to the source image
     * @param int $maxWidth Maximum thumbnail width
     * @param int $maxHeight Maximum thumbnail height
     * @return string|null Path to the generated thumbnail, or null on failure
     */
    private function generateThumbnailFromImage(string $imagePath, int $maxWidth = 200, int $maxHeight = 260): ?string
    {
        try {
            $imageInfo = getimagesize($imagePath);
            if ($imageInfo === false) {
                return null;
            }

            $width = $imageInfo[0];
            $height = $imageInfo[1];
            $type = $imageInfo[2];

            // Load image
            $image = $this->loadImage($imagePath, $type);
            if ($image === false) {
                return null;
            }

            // Calculate scaled dimensions maintaining aspect ratio
            $ratio = min($maxWidth / $width, $maxHeight / $height);
            $newWidth = (int)($width * $ratio);
            $newHeight = (int)($height * $ratio);

            // Create thumbnail
            $thumbnail = imagecreatetruecolor($newWidth, $newHeight);
            if ($thumbnail === false) {
                return null;
            }

            // Fill with white background
            $white = imagecolorallocate($thumbnail, 255, 255, 255);
            imagefill($thumbnail, 0, 0, $white);

            // Resize
            imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

            // Convert to grayscale to match the document
            imagefilter($thumbnail, IMG_FILTER_GRAYSCALE);
            imagefilter($thumbnail, IMG_FILTER_CONTRAST, -30);

            // Save to temp file as JPEG (smaller than PNG for grayscale)
            $thumbnailTemp = tempnam(sys_get_temp_dir(), 'waiver_thumb_');
            if ($thumbnailTemp === false) {
                unset($thumbnail);

                return null;
            }
            $thumbnailPath = $thumbnailTemp . '.jpg';
            rename($thumbnailTemp, $thumbnailPath);

            if (!imagejpeg($thumbnail, $thumbnailPath, 75)) {
                unset($thumbnail);
                unlink($thumbnailPath);

                return null;
            }

            unset($thumbnail);

            return $thumbnailPath;
        } catch (Exception $e) {
            Log::warning('Failed to generate image thumbnail: ');

            return null;
        }
    }

    /**
     * Check if a MIME type is a supported image type
     *
     * @param string $mimeType The MIME type to check
     * @return bool True if MIME type is a supported image
     */
    private function isImageMimeType(string $mimeType): bool
    {
        $supportedMimeTypes = [
            'image/jpeg',
            'image/jpg',
            'image/png',
            'image/gif',
            'image/bmp',
            'image/webp',
            'image/x-ms-bmp',
            'image/x-windows-bmp',
        ];

        return in_array($mimeType, $supportedMimeTypes, true);
    }

    /**
     * Check if a file is a PDF
     *
     * @param string $filePath Path to the file
     * @return bool True if file is a PDF
     */
    public function isPdf(string $filePath): bool
    {
        $pdfService = new PdfProcessingService();

        return $pdfService->isPdf($filePath);
    }
}
