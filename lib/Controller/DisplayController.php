<?php

declare(strict_types=1);

namespace OCA\DICOMViewer\Controller;

include_once realpath(dirname(__FILE__)).DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'Nanodicom'.DIRECTORY_SEPARATOR.'nanodicom.php';

use Nanodicom;
use OC\Files\Filesystem;
use OCA\DICOMViewer\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\EmptyContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\PublicShareController;
use OC\Files\Storage\Wrapper\Wrapper;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Share\IManager;
use OCP\Share\IShare;

class DisplayController extends Controller {

	/** @var IURLGenerator */
	private $urlGenerator;
	private ?IAppManager $appManager = null;

	/**
	 * @param IRequest $request
	 * @param IURLGenerator $urlGenerator
	 */
	public function __construct(IConfig $config,
	    IRequest $request,
		IURLGenerator $urlGenerator,
		LoggerInterface $logger,
		IMimeTypeDetector $mimeTypeDetector,
		IRootFolder $rootFolder,
		IManager $shareManager,
		IUserSession $userSession,
		ISession $session) {
		parent::__construct(Application::APP_ID, $request);
		$this->config = $config;
		$this->urlGenerator = $urlGenerator;
		$this->logger = $logger;
		$this->mimeTypeDetector = $mimeTypeDetector;
		$this->rootFolder = $rootFolder;
		$this->shareManager = $shareManager;
		$this->userSession = $userSession;
		$this->session = $session;

        $this->publicViewerFolderPath = null;
        $this->publicViewerAssetsFolderPath = null;

		$this->appPath = $this->getAppManager()->getAppPath('dicomviewer');
		$viewerFolder = $this->appPath . '/js/public/viewer';
        if (file_exists($viewerFolder)) {
            $this->publicViewerFolderPath = $viewerFolder;
            $this->publicViewerAssetsFolderPath = $viewerFolder . '/assets';
        } else {
            $this->logger->error('Unable to find dicom viewer folder: ' . $viewerFolder);
        }

        $this->dataFolder = $this->config->getSystemValue('datadirectory');
	}

    private function detectMimeType($path) {
        $mimeType = $this->mimeTypeDetector->detectPath($path);
        if ($mimeType === 'application/octet-stream') {
            if (pathinfo($path, PATHINFO_EXTENSION) === 'wasm') {
                $mimeType = 'application/wasm';
            } else {
                $mimeType = mime_content_type($path);
            }
        }
        return $mimeType;
    }

    private function getAppManager(): IAppManager {
        if ($this->appManager !== null) {
            return $this->appManager;
        }
        $this->appManager = \OCP\Server::get(IAppManager::class);
        return $this->appManager;
    }

	private function getNextcloudBasePath() {
	    if ($this->config->getSystemValueBool('htaccess.IgnoreFrontController', false) || getenv('front_controller_active') === 'true') {
	        return $this->urlGenerator->getWebroot();
	    } else {
	        return $this->urlGenerator->getWebroot() . '/index.php';
	    }
	}

    private function getQueryParam($key) {
        $requestUri = $this->request->getRequestUri();
        $qPos = strpos($requestUri, '?');
        if (!$qPos) {
            return null;
        }

        $queryParamsStr = substr($requestUri, $qPos + 1);
        $queryParams = array();
        if ($queryParamsStr !== null) {
            $queryParamsStrSplit = explode('&', $queryParamsStr);
            for ($i = 0; $i < count($queryParamsStrSplit); $i++) {
                $queryParamKeyValueToMapSplit = explode('=', $queryParamsStrSplit[$i]);
                if (count($queryParamKeyValueToMapSplit) === 2 && $queryParamKeyValueToMapSplit[0] === $key) {
                    return urldecode($queryParamKeyValueToMapSplit[1]);
                }
            }
        }

        return null;
    }

    private function arrayFindIndex($array, $searchKey, $searchValue) {
        for ($i = 0; $i < count($array); $i++) {
            if ($array[$i][$searchKey] === $searchValue) {
                return $i;
            }
        }
        return -1;
    }

    private function cleanDICOMTagValue($value) {
        if (is_string($value)) {
            return str_replace('\u0000', '', trim($value));
        }

        return $value;
    }

    // A UID of "0" is a present value. PHP treats that string as falsy, and Nanodicom
    // returns false when the tag is absent, so only a non-empty string counts as present.
    private function isEmptyDICOMUid($value): bool {
        return !is_string($value) || $value === '';
    }

    private function convertToUTF8($d) {
        if (is_array($d)) {
            foreach ($d as $k => $v) {
                $d[$k] = $this->convertToUTF8($v);
            }
        } else if (is_string($d)) {
            // Only convert if not already UTF-8 to avoid double encoding
            if (mb_detect_encoding($d, 'UTF-8', true) === false) {
                return mb_convert_encoding($d, 'UTF-8', 'ISO-8859-1');
            }
            return $d;
        }
        return $d;
    }

    private function getAllDICOMFilesInFolder(Folder $folder, bool $includeExtensionless): array {
        $files = [];
        foreach ($folder->getDirectoryListing() as $node) {
            if (!$node->isReadable()) {
                continue;
            }

            if ($node instanceof Folder) {
                foreach ($this->getAllDICOMFilesInFolder($node, $includeExtensionless) as $file) {
                    $files[] = $file;
                }
            } else if ($node->getType() === 'file' && ($includeExtensionless || $node->getMimetype() === 'application/dicom')) {
                $files[] = $node;
            }
        }
        return $files;
    }

    private function getLocalDicomPath(Node $file): ?string {
        $storage = $file->getStorage();
        if ($this->isEncryptionEnabled() || !$storage->isLocal()) {
            return null;
        }

        // A mounted file's visible path need not match its path on disk.
        $path = $storage->getLocalFile($file->getInternalPath());
        return $path !== false && is_file($path) ? $path : null;
    }

    // A DICOMDIR indexes the content of a medical media instead of holding an image, which
    // its meta header advertises through the Media Storage Directory Storage SOP class.
    private function isDICOMDIR(Node $fileNode): bool {
        $dicomdirSOPClassUID = '1.2.840.10008.1.3.10';
        $tempFilePath = null;

        try {
            $fileFullPath = $this->getLocalDicomPath($fileNode);
            if ($fileFullPath === null) {
                $tempFilePath = tempnam(sys_get_temp_dir(), 'dicom_');
                if ($tempFilePath === false) {
                    return false;
                }
                file_put_contents($tempFilePath, $fileNode->getContent());
                $fileFullPath = $tempFilePath;
            }

            $dicom = Nanodicom::factory($fileFullPath);
            if (!$dicom || !$dicom->is_dicom()) {
                return false;
            }
            $dicom->parse();

            return $this->cleanDICOMTagValue($dicom->value(0x0002, 0x0002)) === $dicomdirSOPClassUID;
        } catch (Exception $e) {
            $this->logger->error('Failed to parse DICOM file: '.$fileNode->getPath());
            return false;
        } finally {
            if (is_string($tempFilePath)) {
                unlink($tempFilePath);
            }
        }
    }

    private function getContentSecurityPolicy() {
        $policy = new EmptyContentSecurityPolicy();
        $policy->addAllowedFontDomain('data: http: *');
        $policy->addAllowedImageDomain('data: http: *');
        $policy->addAllowedScriptDomain('http: *');
        $policy->addAllowedStyleDomain('http: *');
        $policy->addAllowedConnectDomain('http: *');
        $policy->addAllowedWorkerSrcDomain('http: *');
        $policy->addAllowedFrameDomain('http: *');
        $policy->addAllowedFrameAncestorDomain('http: *');
        $policy->allowEvalWasm(true);
        $policy->allowInlineStyle(true);
        $policy->useStrictDynamic(false);
        $policy->useStrictDynamicOnScripts(false);
        return $policy;
    }

    private function isEncryptionEnabled() {
        // Check if server-side encryption is enabled in the config
        $encryptionEnabled = $this->config->getAppValue('encryption', 'enabled', 'no');
        return $encryptionEnabled === 'yes';
    }

    private function encodeUrlPathSegments($url) {
        $segments = explode('/', $url);

        foreach ($segments as $index => $segment) {
            if ($segment !== '') {
                $segments[$index] = rawurlencode($segment);
            }
        }

        return implode('/', $segments);
    }

    private function generateDICOMJson(array $files, ?string $selectedPath, string $downloadUrlPrefix, ?Folder $urlRoot): array {
        $dicomJson = array('studies' => array());

        foreach ($files as $file) {
            // For a public share of one file, the file is served at the DAV root.
            $relativePath = $urlRoot === null ? '/' : $urlRoot->getRelativePath($file->getPath());
            if ($relativePath === null) {
                continue;
            }
            $fileUrl = $this->urlGenerator->getAbsoluteURL(
                $this->encodeUrlPathSegments($downloadUrlPrefix.$relativePath)
            );

            $tempFilePath = null;
            try {
                $fileFullPath = $this->getLocalDicomPath($file);
                if ($fileFullPath === null) {
                    $tempFilePath = tempnam(sys_get_temp_dir(), 'dicom_');
                    if ($tempFilePath === false) {
                        continue;
                    }
                    file_put_contents($tempFilePath, $file->getContent());
                    $fileFullPath = $tempFilePath;
                }

                $dicom = Nanodicom::factory($fileFullPath);
                if (!$dicom || !$dicom->is_dicom()) {
                    continue;
                }
                $dicom->parse()->profiler_diff('parse');
            } catch (Exception $e) {
                $this->logger->error('Failed to parse DICOM file: '.$file->getPath());
                continue;
            } finally {
                if (is_string($tempFilePath)) {
                    unlink($tempFilePath);
                }
            }

            $StudyInstanceUID = $this->cleanDICOMTagValue($dicom->value(0x0020, 0x000D));
            $StudyDate = $this->cleanDICOMTagValue($dicom->value(0x0008, 0x0020));
            $StudyTime = $this->cleanDICOMTagValue($dicom->value(0x0008, 0x0030));
            $StudyDescription = $this->cleanDICOMTagValue($dicom->value(0x0008, 0x1030));
            $PatientName = $this->cleanDICOMTagValue($dicom->value(0x0010, 0x0010));
            $PatientID = $this->cleanDICOMTagValue($dicom->value(0x0010, 0x0020));
            $PatientBirthDate = $this->cleanDICOMTagValue($dicom->value(0x0010, 0x0030));
            $AccessionNumber = $this->cleanDICOMTagValue($dicom->value(0x0008, 0x0050));
            $PatientAge = $this->cleanDICOMTagValue($dicom->value(0x0010, 0x1010));
            $PatientSex = $this->cleanDICOMTagValue($dicom->value(0x0010, 0x0040));
            $NumInstances = 0;
            $Modalities = '';
            $SeriesInstanceUID = $this->cleanDICOMTagValue($dicom->value(0x0020, 0x000E));
            $SeriesDescription = $this->cleanDICOMTagValue($dicom->value(0x0008, 0x103E));
            $SeriesNumber = $this->cleanDICOMTagValue($dicom->value(0x0020, 0x0011));
            $Modality = $this->cleanDICOMTagValue($dicom->value(0x0008, 0x0060));
            $SliceThickness = $this->cleanDICOMTagValue($dicom->value(0x0018, 0x0050));
            $Columns = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x0011));
            $Rows = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x0010));
            $InstanceNumber = $this->cleanDICOMTagValue($dicom->value(0x0020, 0x0013));
            $SOPClassUID = $this->cleanDICOMTagValue($dicom->value(0x0008, 0x0016));
            $PhotometricInterpretation = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x0004));
            $BitsAllocated = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x0100));
            $BitsStored = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x0101));
            $PixelRepresentation = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x0103));
            $SamplesPerPixel = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x0002));
            $PixelSpacing = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x0030));
            $HighBit = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x0102));
            $ImageOrientationPatient = $this->cleanDICOMTagValue($dicom->value(0x0020, 0x0037));
            $ImagePositionPatient = $this->cleanDICOMTagValue($dicom->value(0x0020, 0x0032));
            $FrameOfReferenceUID = $this->cleanDICOMTagValue($dicom->value(0x0020, 0x0052));
            $ImageType = $this->cleanDICOMTagValue($dicom->value(0x0008, 0x0008));
            $Modality = $this->cleanDICOMTagValue($dicom->value(0x0008, 0x0060));
            $SOPInstanceUID = $this->cleanDICOMTagValue($dicom->value(0x0008, 0x0018));
            $WindowCenter = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x1050));
            $WindowWidth = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x1051));
            $SeriesDate = $this->cleanDICOMTagValue($dicom->value(0x0008, 0x0021));
            $NumberOfFrames = $this->cleanDICOMTagValue($dicom->value(0x0028, 0x0008));
            $MIMETypeOfEncapsulatedDocument = $this->cleanDICOMTagValue($dicom->value(0x0042, 0x0012));
            $EncapsulatedDocument = $dicom->value(0x0042, 0x0011);

            if ($this->isEmptyDICOMUid($StudyInstanceUID) || $this->isEmptyDICOMUid($SeriesInstanceUID) || $this->isEmptyDICOMUid($SOPInstanceUID)) {
                // Skip if any of the required tags are missing
                continue;
            }

            // STUDY
            $studyIndex = $this->arrayFindIndex($dicomJson['studies'], 'StudyInstanceUID', $StudyInstanceUID);
            if ($studyIndex < 0) {
                $study = array(
                    'StudyInstanceUID' => $StudyInstanceUID,
                    'StudyDate' => $StudyDate,
                    'StudyTime' => $StudyTime,
                    'StudyDescription' => $StudyDescription,
                    'PatientName' => $PatientName,
                    'PatientID' => $PatientID,
                    'PatientBirthDate' => $PatientBirthDate,
                    'AccessionNumber' => $AccessionNumber,
                    'PatientAge' => $PatientAge,
                    'PatientSex' => $PatientSex,
                    'NumInstances' => $NumInstances,
                    'Modalities' => $Modalities,
                    'series' => array(),
                );
                array_push($dicomJson['studies'], $study);
                $studyIndex = count($dicomJson['studies']) - 1;
            }

            // SERIES
            $seriesIndex = $this->arrayFindIndex($dicomJson['studies'][$studyIndex]['series'], 'SeriesInstanceUID', $SeriesInstanceUID);
            if ($seriesIndex < 0) {
                $series = array(
                    'SeriesInstanceUID' => $SeriesInstanceUID,
                    'SeriesDescription' => $SeriesDescription,
                    'SeriesNumber' => $SeriesNumber,
                    'Modality' => $Modality,
                    'SliceThickness' => $SliceThickness,
                    'instances' => array(),
                );
                array_push($dicomJson['studies'][$studyIndex]['series'], $series);
                $seriesIndex = count($dicomJson['studies'][$studyIndex]['series']) - 1;
            }

            // INSTANCE
            $instance = array(
                'metadata' => array(
                    'selected' => $file->getPath() === $selectedPath,
                    'Columns' => $Columns,
                    'Rows' => $Rows,
                    'InstanceNumber' => $InstanceNumber,
                    'SOPClassUID' => $SOPClassUID,
                    'PhotometricInterpretation' => $PhotometricInterpretation,
                    'BitsAllocated' => $BitsAllocated,
                    'BitsStored' => $BitsStored,
                    'PixelRepresentation' => $PixelRepresentation,
                    'SamplesPerPixel' => $SamplesPerPixel,
                    'PixelSpacing' => $PixelSpacing ? array_map('trim', explode('\\', $PixelSpacing)) : $PixelSpacing,
                    'HighBit' => $HighBit,
                    'ImageOrientationPatient' => $ImageOrientationPatient ? array_map('trim', explode('\\', $ImageOrientationPatient)) : $ImageOrientationPatient,
                    'ImagePositionPatient' => $ImagePositionPatient ? array_map('trim', explode('\\', $ImagePositionPatient)) : $ImagePositionPatient,
                    'FrameOfReferenceUID' => $FrameOfReferenceUID,
                    'ImageType' => $ImageType ? array_map('trim', explode('\\', $ImageType)) : null,
                    'Modality' => $Modality,
                    'SOPInstanceUID' => $SOPInstanceUID,
                    'SeriesInstanceUID' => $SeriesInstanceUID,
                    'StudyInstanceUID' => $StudyInstanceUID,
                    'WindowCenter' => $WindowCenter ? explode('\\', $WindowCenter)[0] : $WindowCenter,
                    'WindowWidth' => $WindowWidth ? explode('\\', $WindowWidth)[0] : $WindowWidth,
                    'SeriesDate' => $SeriesDate,
                    'NumberOfFrames' => $NumberOfFrames,
                ),
                'url' => 'dicomweb:'.$fileUrl,
            );

            if ($EncapsulatedDocument !== false) {
                $instance['metadata']['MIMETypeOfEncapsulatedDocument'] = $MIMETypeOfEncapsulatedDocument ?: 'application/pdf';
                $instance['metadata']['EncapsulatedDocument'] = array(
                    'InlineBinary' => base64_encode($EncapsulatedDocument),
                );
            }

            if ($NumberOfFrames > 1) {
                for ($i = 1; $i <= $NumberOfFrames; $i++) {
                    $instance['url'] = 'dicomweb:'.$fileUrl.'?frame='.$i;
                    array_push($dicomJson['studies'][$studyIndex]['series'][$seriesIndex]['instances'], $instance);
                }
            } else {
                array_push($dicomJson['studies'][$studyIndex]['series'][$seriesIndex]['instances'], $instance);
            }

            $dicomJson['studies'][$studyIndex]['NumInstances']++;
            if ($dicomJson['studies'][$studyIndex]['Modalities'] == '' || !in_array($Modality, explode(',', $dicomJson['studies'][$studyIndex]['Modalities']))) {
                if ($dicomJson['studies'][$studyIndex]['Modalities'] == '') {
                    $dicomJson['studies'][$studyIndex]['Modalities'] = $Modality;
                } else {
                    $dicomJson['studies'][$studyIndex]['Modalities'] .= ','.$Modality;
                }
            }
        }

        return $dicomJson;
    }

	/**
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @return TemplateResponse
	 */
	public function showDICOMViewer(): TemplateResponse {
		$params = [
			'urlGenerator' => $this->urlGenerator,
			'ignoreFrontController' => $this->config->getSystemValueBool('htaccess.IgnoreFrontController', false) || getenv('front_controller_active') === 'true',
			'dicomViewerAppPath' => $this->appPath
		];

		$response = new TemplateResponse(Application::APP_ID, 'viewer', $params, 'blank');
		$response->setContentSecurityPolicy($this->getContentSecurityPolicy());
		$response->addHeader('Cross-Origin-Opener-Policy', 'same-origin');
		$response->addHeader('Cross-Origin-Embedder-Policy', 'require-corp');

		return $response;
	}

	/**
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @return TemplateResponse
	 */
	public function showDICOMViewerModeViewer(): TemplateResponse {
		$params = [
			'urlGenerator' => $this->urlGenerator,
			'ignoreFrontController' => $this->config->getSystemValueBool('htaccess.IgnoreFrontController', false) || getenv('front_controller_active') === 'true',
			'dicomViewerAppPath' => $this->appPath
		];

		$response = new TemplateResponse(Application::APP_ID, 'viewer', $params, 'blank');
		$response->setContentSecurityPolicy($this->getContentSecurityPolicy());
		$response->addHeader('Cross-Origin-Opener-Policy', 'same-origin');
		$response->addHeader('Cross-Origin-Embedder-Policy', 'require-corp');

		return $response;
	}

	/**
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @return TemplateResponse
	 */
	public function showDICOMViewerModeJson(): TemplateResponse {
		$params = [
			'urlGenerator' => $this->urlGenerator,
			'ignoreFrontController' => $this->config->getSystemValueBool('htaccess.IgnoreFrontController', false) || getenv('front_controller_active') === 'true',
			'dicomViewerAppPath' => $this->appPath
		];

		$response = new TemplateResponse(Application::APP_ID, 'viewer', $params, 'blank');
		$response->setContentSecurityPolicy($this->getContentSecurityPolicy());
		$response->addHeader('Cross-Origin-Opener-Policy', 'same-origin');
		$response->addHeader('Cross-Origin-Embedder-Policy', 'require-corp');

		return $response;
	}

	/**
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @param string $filepath
	 * @return StreamResponse
	 */
	public function getDICOMViewerFile(string $filepath): StreamResponse {
	    $filename = str_replace('viewer/', '', $filepath);
	    $fullFilePath = $this->publicViewerFolderPath . '/' . $filename;
	    $fpHandle = null;

        // Replace nextcloud base path with the actual path in this environment
        // TODO: Move this to replace __NEXTCLOUD_BASE_PATH__ on app install and htaccess update only
	    if (str_ends_with($fullFilePath, '.html') || str_ends_with($fullFilePath, '.js') || str_ends_with($fullFilePath, '.css')) {
	    	$fpHandle = fopen('php://temp/maxmemory:'.$filename.'.customized', 'r+');
	        fputs($fpHandle, str_replace('__NEXTCLOUD_BASE_PATH__', $this->getNextcloudBasePath(), file_get_contents($fullFilePath)));
	        rewind($fpHandle);
	    } else {
	        $fpHandle = fopen($fullFilePath, 'rb');
	    }

        $response = new StreamResponse($fpHandle);
	    $fileMimeType = mime_content_type($fullFilePath);
        $response->addHeader('Content-Disposition', 'attachment; filename="' . rawurldecode($filename) . '"');
        $response->addHeader('Content-Type', $this->detectMimeType($fullFilePath));
		$response->setContentSecurityPolicy($this->getContentSecurityPolicy());
		$response->addHeader('Cross-Origin-Opener-Policy', 'same-origin');
		$response->addHeader('Cross-Origin-Embedder-Policy', 'require-corp');

		return $response;
	}

	/**
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @param string $assetpath
	 * @return StreamResponse
	 */
	public function getDICOMViewerAsset(string $assetpath): StreamResponse {
        $filename = str_replace('viewer/', '', $assetpath);
	    $fullFilePath = $this->publicViewerAssetsFolderPath . '/' . $filename;

        $response = new StreamResponse(fopen($fullFilePath, 'rb'));
        $response->addHeader('Content-Disposition', 'attachment; filename="' . rawurldecode($filename) . '"');
        $response->addHeader('Content-Type', $this->detectMimeType($fullFilePath));
		$response->setContentSecurityPolicy($this->getContentSecurityPolicy());
		$response->addHeader('Cross-Origin-Opener-Policy', 'same-origin');
		$response->addHeader('Cross-Origin-Embedder-Policy', 'require-corp');

		return $response;
	}

	/**
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @param string $assetpath
	 * @return StreamResponse
	 */
	public function getDICOMViewerAssetSub(string $assetpath): StreamResponse {
        $filename = str_replace('viewer/', '', $assetpath);
        $fullFilePath = $this->publicViewerAssetsFolderPath . '/' . $filename;

        $response = new StreamResponse(fopen($fullFilePath, 'rb'));
        $response->addHeader('Content-Disposition', 'attachment; filename="' . rawurldecode($filename) . '"');
        $response->addHeader('Content-Type', $this->detectMimeType($fullFilePath));
        $response->setContentSecurityPolicy($this->getContentSecurityPolicy());
        $response->addHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $response->addHeader('Cross-Origin-Embedder-Policy', 'require-corp');

        return $response;
    }

	/**
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @param string $assetpath
	 * @return StreamResponse
	 */
	public function getDICOMViewerAssetImages(string $assetpath): StreamResponse {
        $filename = str_replace('viewer/', '', $assetpath);
	    $fullFilePath = $this->publicViewerAssetsFolderPath . '/images/' . $filename;

        $response = new StreamResponse(fopen($fullFilePath, 'rb'));
        $response->addHeader('Content-Disposition', 'attachment; filename="' . rawurldecode($filename) . '"');
        $response->addHeader('Content-Type', $this->detectMimeType($fullFilePath));
		$response->setContentSecurityPolicy($this->getContentSecurityPolicy());
		$response->addHeader('Cross-Origin-Opener-Policy', 'same-origin');
		$response->addHeader('Cross-Origin-Embedder-Policy', 'require-corp');

		return $response;
	}

	/**
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @param string $assetpath
	 * @return StreamResponse
	 */
	public function getDICOMViewerAssetSubImages(string $assetpath): StreamResponse {
        $filename = str_replace('viewer/', '', $assetpath);
        $fullFilePath = $this->publicViewerAssetsFolderPath . '/images/' . $filename;

        $response = new StreamResponse(fopen($fullFilePath, 'rb'));
        $response->addHeader('Content-Disposition', 'attachment; filename="' . rawurldecode($filename) . '"');
        $response->addHeader('Content-Type', $this->detectMimeType($fullFilePath));
        $response->setContentSecurityPolicy($this->getContentSecurityPolicy());
        $response->addHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $response->addHeader('Cross-Origin-Embedder-Policy', 'require-corp');

        return $response;
    }

	/**
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @return JSONResponse
	 */
    public function getDICOMJson(): JSONResponse {
        $fileQueryParams = explode('|', $this->getQueryParam('file') ?? '');
        $fileId = filter_var($fileQueryParams[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($fileId === false) {
            return new JSONResponse([], Http::STATUS_BAD_REQUEST);
        }

        $currentUserId = $this->userSession->getUser()->getUID();
        $userFolder = $this->rootFolder->getUserFolder($currentUserId);
        $requestedPath = $this->getQueryParam('path');
        $file = null;

        // Keep accepting owner|fileId|flag links. Resolve the ID within the
        // viewer's mounts, using the clicked path when the ID has several mounts.
        foreach ($userFolder->getById($fileId) as $node) {
            if ($node->isReadable() && ($requestedPath === null || $userFolder->getRelativePath($node->getPath()) === $requestedPath)) {
                $file = $node;
                break;
            }
        }
        if ($file === null) {
            return new JSONResponse([], Http::STATUS_NOT_FOUND);
        }

        $includeExtensionless = ($fileQueryParams[2] ?? '') === '1';
        $selectedPath = $file instanceof Folder ? null : $file->getPath();
        // A DICOMDIR indexes extensionless images in its containing folder.
        if ($selectedPath !== null && $this->isDICOMDIR($file)) {
            $selectedPath = null;
            $includeExtensionless = true;
        }

        if (!($file instanceof Folder) && $file->getInternalPath() === '') {
            // A share of one file is mounted directly. Its visible parent can
            // contain unrelated files belonging to the recipient.
            $files = [$file];
        } else {
            $folder = $file instanceof Folder ? $file : $file->getParent();
            $files = $this->getAllDICOMFilesInFolder($folder, $includeExtensionless);
        }

        $downloadUrlPrefix = 'remote.php/dav/files/'.$currentUserId;
        $dicomJson = $this->generateDICOMJson($files, $selectedPath, $downloadUrlPrefix, $userFolder);
        $dicomJson['hideCapture'] = $this->isDownloadHidden($file);
        return new JSONResponse($this->convertToUTF8($dicomJson));
    }

    /**
     * A recipient, including a guest, sees the file through a share mount.
     * Hide JPG/PNG capture when that share does not allow download.
     * The owner's own copy is not a share mount, so capture stays available.
     */
    private function isDownloadHidden(Node $node): bool {
        $storage = $node->getStorage();
        if (!$storage->instanceOfStorage(ISharedStorage::class)) {
            return false;
        }

        if ($storage instanceof Wrapper) {
            $sharedStorage = $storage->getInstanceOfStorage(ISharedStorage::class);
            if ($sharedStorage instanceof ISharedStorage) {
                $storage = $sharedStorage;
            }
        }

        if (!$storage instanceof ISharedStorage) {
            return false;
        }

        $share = $storage->getShare();
        return $share->getHideDownload() || !$share->canDownload();
    }

    /**
     * A password-protected link is readable after the visitor enters the password
     * on the Nextcloud share page. That page stores the token in the session.
     */
    private function isPublicShareAuthenticated(IShare $share): bool {
        $passwordHash = $share->getPassword();
        if ($passwordHash === null || $passwordHash === '') {
            return true;
        }

        $allowedTokens = json_decode($this->session->get(PublicShareController::DAV_AUTHENTICATED_FRONTEND) ?? '[]', true);
        if (is_array($allowedTokens) && ($allowedTokens[$share->getToken()] ?? '') === $passwordHash) {
            return true;
        }

        // The public WebDAV endpoint records the share id in the same session.
        $allowedShareIds = $this->session->get('public_link_authenticated');
        return is_array($allowedShareIds) && in_array($share->getId(), $allowedShareIds, false);
    }

	/**
	 * @PublicPage
     * @NoCSRFRequired
     * @UseSession
     *
     * @return JSONResponse
     */
    public function getPublicDICOMJson(): JSONResponse {
        $fileQueryParams = explode('|', $this->getQueryParam('file'));
        $shareToken = $fileQueryParams[0];
        $filepath = ltrim($fileQueryParams[1], '/');

        try {
            $share = $this->shareManager->getShareByToken($shareToken);
            if ($share == null) {
                $response = new JSONResponse(array());
                return $response;
            }

            if (!$this->isPublicShareAuthenticated($share)) {
                return new JSONResponse(array(), Http::STATUS_FORBIDDEN);
            }

            $selectedPath = null;
            $shareNode = $share->getNode();
            $urlRoot = null;
            if ($shareNode instanceof Folder) {
                $urlRoot = $shareNode;
                $selectedNode = $shareNode;
                if (!empty($filepath)) {
                    try {
                        $selectedNode = $shareNode->get($filepath);
                    } catch (NotFoundException $e) {
                        $selectedNode = $shareNode;
                    }
                }

                $folder = $selectedNode instanceof Folder ? $selectedNode : $selectedNode->getParent();
                $selectedPath = $selectedNode instanceof Folder ? null : $selectedNode->getPath();
                $files = $this->getAllDICOMFilesInFolder($folder, true);
            } else {
                $files = [$shareNode];
            }

            // Use WebDAV public endpoint for file downloads (public.php is a direct entry point, not routed via index.php)
            $downloadUrlPrefix = $this->urlGenerator->getWebroot().'/public.php/dav/files/'.$shareToken;
            $dicomJson = $this->generateDICOMJson($files, $selectedPath, $downloadUrlPrefix, $urlRoot);

            // Hide capture tool in viewer when download is hidden in public share link
            $dicomJson['hideCapture'] = $share->getHideDownload();

            $dicomJson = $this->convertToUTF8($dicomJson);
            $response = new JSONResponse($dicomJson);
            return $response;
        } catch (Exception $exception) {
            $response = new JSONResponse(array());
            return $response;
        }
    }
}
