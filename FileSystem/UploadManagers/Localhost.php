<?php

namespace Webkul\UVDesk\CoreFrameworkBundle\FileSystem\UploadManagers;

use PhpMimeMailParser\Attachment;
use Webkul\UVDesk\CoreFrameworkBundle\Utils\TokenGenerator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Webkul\UVDesk\CoreFrameworkBundle\FileSystem\FileUploadServiceInterface;

class Localhost implements FileUploadServiceInterface
{
    const UPLOAD_DIRECTORY = 'assets';
    const PRIVATE_DIRECTORY = 'var/uploads';
    const PRIVATE_PREFIXES = ['threads'];
    const TRUSTED_PREFIXES = ['knowledgebase', 'website'];

    const BLOCKED_EXTENSIONS = [
        'php', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'pht', 'phtm', 'phar', 'phps', 'pgif', 'inc',
        'shtml', 'shtm', 'stm', 'htaccess', 'htpasswd', 'ini', 'config',
        'js', 'mjs', 'cjs', 'jsp', 'jspx', 'jsw', 'jsv', 'jspf', 'asp', 'aspx', 'asa', 'asax', 'ascx', 'ashx', 'asmx', 'axd', 'cer', 'cshtml', 'vbhtml',
        'exe', 'com', 'bat', 'cmd', 'msi', 'msp', 'dll', 'scr', 'pif', 'cpl', 'sys', 'vbs', 'vbe', 'wsf', 'wsh', 'ws', 'hta', 'ps1', 'psm1', 'reg', 'lnk',
        'sh', 'bash', 'zsh', 'csh', 'ksh', 'cgi', 'pl', 'pm', 'py', 'pyc', 'rb', 'jar', 'war', 'swf',
        'html', 'htm', 'xhtml', 'xht',
    ];

    const SAFE_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'tif', 'tiff', 'heic',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'txt', 'csv', 'log',
        'zip', 'rar', '7z', 'gz', 'tgz', 'tar',
        'mp3', 'wav', 'ogg', 'm4a', 'mp4', 'mov', 'avi', 'mkv', 'webm',
        'eml', 'msg', 'ics', 'vcf',
    ];

    private $container;
    private $requestStack;
    private $projectRootDirectory;
    private $documentRootDirectory;
    private $privateRootDirectory;
    
    public function __construct(ContainerInterface $container, RequestStack $requestStack)
    {
        $this->container = $container;
        $this->requestStack = $requestStack;
        
        $this->projectRootDirectory = $container->get('kernel')->getProjectDir();
        $this->documentRootDirectory = str_replace('//', '/', $this->projectRootDirectory . '/public');
        $this->privateRootDirectory = $this->projectRootDirectory . '/' . self::PRIVATE_DIRECTORY;
    }

    private function createMissingDirectories($pathToDirectory = null)
    {
        $missingDirectories = [];
        $activeDirectoryIterations = explode('/', $pathToDirectory);
        
        // Gather missing directories
        do {
            $directory_exists = true;
            $pathToActiveDirectory = implode('/', $activeDirectoryIterations);

            if (false == is_dir($pathToActiveDirectory)) {
                $directory_exists = false;
                $missingDirectories[] = array_pop($activeDirectoryIterations);
            }
        } while ($directory_exists == false);
        
        // Iteratively create missing directories
        if (!empty($missingDirectories)) {
            $missingDirectories = array_reverse($missingDirectories);

            foreach ($missingDirectories as $directory) {
                $activeDirectoryIterations[] = $directory;
                $pathToActiveDirectory = implode('/', $activeDirectoryIterations);

                if (!is_dir($pathToActiveDirectory)) {
                    mkdir($pathToActiveDirectory, 0777, true);
                }
            }
        }
    }

    private function resolvePathToAsset($fileName, $prefix = null)
    {
        $relativePathToAssetDirectory = str_replace('//', '/', sprintf('/%s/%s', self::UPLOAD_DIRECTORY, $prefix));

        if ('/' == substr($relativePathToAssetDirectory, -1)) {
            $relativePathToAssetDirectory = substr($relativePathToAssetDirectory, 0, -1);
        }
        
        $rootDirectory = self::hasPrefix($prefix, self::PRIVATE_PREFIXES) ? $this->privateRootDirectory : $this->documentRootDirectory;
        $absolutePathToAssetDirectory = $rootDirectory . $relativePathToAssetDirectory;
        $this->createMissingDirectories($absolutePathToAssetDirectory);

        $relativePathToAsset = str_replace('//', '/', $relativePathToAssetDirectory . "/$fileName");
        $absolutePathToAsset = str_replace('//', '/', $absolutePathToAssetDirectory . "/$fileName");

        return array($relativePathToAsset, $absolutePathToAsset);
    }

    public function uploadFile(UploadedFile $temporaryFile, $prefix = null, bool $renameFile = true)
    {
        $fileName = $temporaryFile->getClientOriginalName();

        if (true == $renameFile) {
            $fileName = sprintf('%s%s', TokenGenerator::generateToken(16), $temporaryFile->guessExtension() ? '.' . $temporaryFile->guessExtension() : '');
        }

        $fileName = self::hasPrefix($prefix, self::TRUSTED_PREFIXES) ? self::safeFileName($fileName) : self::storageFileName($fileName);
        list($relativePath, $absolutePath) = $this->resolvePathToAsset($fileName, $prefix);
        
        // Upload file to target directory
        $relativeTargetDirectory = substr($absolutePath, 0, strrpos($absolutePath, '/'));
        $uploadedFile = $temporaryFile->move($relativeTargetDirectory, $fileName);

        return [
            'name'           => $fileName,
            'path'           => $relativePath,
            'isPathRelative' => true,
            'size'           => $uploadedFile->getSize(),
            'content-type'   => $uploadedFile->getMimeType(),
        ];
    }

    public function uploadEmailAttachment(Attachment $attachmentStream, $prefix = null, bool $renameFile = false)
    {
        $displayName = self::safeFileName($attachmentStream->getFilename());
        $fileName = $displayName;

        if (true == $renameFile) {
            $fileName = sprintf('%s%s', TokenGenerator::generateToken(16), strrchr($fileName, '.') ?: '');
        }

        $fileName = self::hasPrefix($prefix, self::TRUSTED_PREFIXES) ? self::safeFileName($fileName) : self::storageFileName($fileName);
        list($relativePath, $absolutePath) = $this->resolvePathToAsset($fileName, $prefix);

        // Upload file to target directory
        file_put_contents($absolutePath, $attachmentStream->getStream());

        return [
            'name'           => $displayName,
            'path'           => $relativePath,
            'isPathRelative' => true,
            'size'           => filesize($absolutePath),
            'content-type'   => $attachmentStream->getContentType(),
        ];
    }

    public static function safeFileName($name): string
    {
        $name = basename(str_replace('\\', '/', (string) $name));
        $name = trim(preg_replace('/["\x00-\x1F\x7F]/', '', $name));

        $parts = explode('.', $name);
        $safeParts = [array_shift($parts)];
        foreach ($parts as $part) {
            if (!in_array(strtolower(trim($part)), self::BLOCKED_EXTENSIONS, true)) {
                $safeParts[] = $part;
            }
        }

        $name = rtrim(implode('.', $safeParts), '. ');

        return '' === $name ? 'attachment' : $name;
    }

    private static function hasPrefix($prefix, array $prefixes): bool
    {
        return in_array(strtok(trim((string) $prefix, '/'), '/'), $prefixes, true);
    }

    public static function storageFileName($name): string
    {
        $name = self::safeFileName($name);
        $dot = strrpos($name, '.');
        $extension = false === $dot ? '' : strtolower(substr($name, $dot + 1));

        if ('' !== $extension && in_array($extension, self::SAFE_EXTENSIONS, true)) {
            return $name;
        }

        return str_replace('.', '_', $name) . '.bin';
    }
}
