<?php
/*
	$Project$
	$Author$

	$Version$ ($Revision$)

	Updating of installed packages in the Extension Installer: a package with an existing code replaces
	the stored one on upload, the 'Update files' action replaces the files of an installed package.
*/

namespace Opencart\Admin\Controller\Extension\KaExtensions\Marketplace;

use \extension\ka_extensions\KamodManager;
use \extension\ka_extensions\Directory;

/**
	Kamod override of the Extension Installer. It lets the administrator update any installed package
	without uninstalling it: the new package is uploaded with the same file name, then the 'Update files'
	button replaces the files of the package. Extensions (oc_extension), settings, permissions and the
	state of Ka Extensions modules are not changed.

	@internal
*/
class Installer extends \Opencart\Admin\Controller\Marketplace\Installer {

	use \Opencart\Extension\KaExtensions\System\TraitController;

	// the names of the temporary directories in the extension directory, the code is added to them
	const NEW_DIR_PREFIX = '.ka_update_new_';
	const OLD_DIR_PREFIX = '.ka_update_old_';


	/**
	Adds the 'Update files' button and the badge of a waiting archive to the installed packages whose
	stored archive has a version different from the installed one.

	@return string The rendered list of packages.
	*/
	public function getList(): string {

		$this->load->language('extension/ka_extensions/installer');

		$this->disableRender();
		parent::getList();
		$this->enableRender();

		$data     = $this->getRenderData();
		$template = $this->getRenderTemplate();

		$token = $this->session->data['user_token'];

		foreach ($data['extensions'] as $k => $extension) {
			$data['extensions'][$k]['update']      = '';
			$data['extensions'][$k]['new_version'] = '';

			if ($extension['code'] == 'opencart') {
				continue;
			}

			$stored_version    = $this->getStoredPackageVersion($extension['code']);
			$installed_version = $this->getInstalledVersion($extension['code'], (string)$extension['version']);

			// the button and the badge are shown only when the stored archive has another version
			if ($stored_version === '' || $stored_version == $installed_version) {
				continue;
			}

			if (!empty($extension['status'])) {
				$data['extensions'][$k]['update'] = $this->url->link('marketplace/installer.updateFiles', 'user_token=' . $token . '&extension_install_id=' . $extension['extension_install_id']);
			}

			$data['extensions'][$k]['new_version'] = sprintf($this->language->get('text_new_version'), $stored_version);
		}

		$data['button_update_files'] = $this->language->get('button_update_files');

		$output = $this->load->view($template, $data);

		return $output;
	}


	/**
	Uploads a package. A package with an existing install record replaces the stored package only:
	the install record (version and other install.json data) is not changed, it is updated when the
	'Update files' action applies the archive. A package without an install record is uploaded by the
	core Extension Installer.

	@return void
	*/
	public function upload(): void {

		$code = $this->getUploadCode();

		if ($code !== '' && $code != 'opencart' && $this->isKnownPackage($code)) {
			$this->replaceUpload($code);
			return;
		}

		parent::upload();
	}


	/**
	Replaces the files of an installed package by the stored package (the one uploaded last): the
	directory of the extension is cleared and the package is extracted again, the path records are
	created again and the OCMOD modification of the package is updated. The files are extracted to
	a temporary directory and swapped with the old directory, so a failure does not damage the
	installed extension. The 'active.kamod' marker is kept.

	Nothing in oc_extension, the settings, the permissions or the state of the modification is
	changed. The kamod cache is marked as invalid.

	@return void
	*/
	public function updateFiles(): void {

		$this->load->language('marketplace/installer');
		$this->load->language('extension/ka_extensions/installer');
		$this->load->model('setting/extension');
		$this->load->model('setting/modification');

		$json = [];

		$extension_install_id = 0;
		if (isset($this->request->get['extension_install_id'])) {
			$extension_install_id = (int)$this->request->get['extension_install_id'];
		}

		$install_info = [];
		$package      = [];
		$file         = '';
		$result       = [];

		if (!$this->user->hasPermission('modify', 'marketplace/installer')) {
			$json['error'] = $this->language->get('error_permission');
		}

		if (!$json) {
			$install_info = $this->model_setting_extension->getInstall($extension_install_id);

			if (!$install_info) {
				$json['error'] = $this->language->get('error_extension');
			} elseif ($install_info['code'] == 'opencart') {
				$json['error'] = $this->language->get('error_default');
			} elseif (empty($install_info['status'])) {
				$json['error'] = $this->language->get('error_not_installed');
			}
		}

		if (!$json) {
			$file = DIR_STORAGE . 'marketplace/' . $install_info['code'] . '.ocmod.zip';

			if (!is_file($file)) {
				$json['error'] = sprintf($this->language->get('error_file'), $install_info['code'] . '.ocmod.zip');
			}
		}

		if (!$json) {
			$package = $this->readInstallJson($file);

			if ($package['error']) {
				$json['error'] = $this->language->get($package['error']);
			}
		}

		if (!$json) {
			$stored_version    = isset($package['info']['version']) ? (string)$package['info']['version'] : '';
			$installed_version = $this->getInstalledVersion($install_info['code'], (string)$install_info['version']);

			if ($stored_version == $installed_version) {
				$json['error'] = $this->language->get('error_same_version');
			}
		}

		if (!$json) {
			$result = $this->replaceFiles($install_info, $file, $package['info']);

			if ($result['error']) {
				$json['error'] = $this->language->get($result['error']);
			}
		}

		if (!$json) {
			$json = $this->getUpdateResponse($result);
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}


	/*
		Returns the code of the uploaded package (the file name without .ocmod.zip) or an empty string.
	*/
	protected function getUploadCode(): string {

		$code = '';

		if (isset($this->request->files['file']['name'])) {
			$filename = basename($this->request->files['file']['name']);
			$code     = basename($filename, '.ocmod.zip');
		}

		return $code;
	}


	/*
		A package is known when the install record exists (the core upload refuses it then).
	*/
	protected function isKnownPackage(string $code): bool {

		$this->load->model('setting/extension');

		$install_info = $this->model_setting_extension->getInstallByCode($code);

		$is_known = !empty($install_info);

		return $is_known;
	}


	/*
		The upload of a package with a known code. The checks are the same as in the Extension Installer:
		the permission, the upload, the file name and type, the zip archive and install.json.
	*/
	protected function replaceUpload(string $code): void {

		$this->load->language('marketplace/installer');
		$this->load->language('extension/ka_extensions/installer');
		$this->load->model('setting/extension');

		$json = [];

		$upload   = $this->request->files['file'];
		$filename = basename($upload['name']);
		$file     = DIR_STORAGE . 'marketplace/' . $filename;

		if (!$this->user->hasPermission('modify', 'marketplace/installer')) {
			$json['error'] = $this->language->get('error_permission');
		}

		if (!$json && $upload['error'] != UPLOAD_ERR_OK) {
			$json['error'] = $this->language->get('error_upload_' . $upload['error']);
		}

		if (!$json && !oc_validate_length($filename, 1, 128)) {
			$json['error'] = $this->language->get('error_filename');
		}

		if (!$json && (substr($filename, -10) != '.ocmod.zip' || $code == '.' || $code == '..')) {
			$json['error'] = $this->language->get('error_file_type');
		}

		if (!$json) {
			$package = $this->readInstallJson($upload['tmp_name']);

			if ($package['error']) {
				$json['error'] = $this->language->get($package['error']);
			}
		}

		if (!$json && !move_uploaded_file($upload['tmp_name'], $file)) {
			$json['error'] = $this->language->get('error_upload');
		}

		if (!$json) {
			$install_info = $this->model_setting_extension->getInstallByCode($code);
			$json['success'] = $this->language->get('text_upload_replaced');

			if (empty($install_info['status'])) {
				$json['success'] = $this->language->get('text_upload');
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}


	/*
		Reads install.json of a package. Returns the info array or the error language key.
	*/
	protected function readInstallJson(string $file): array {

		$result = ['error' => '', 'info' => []];

		$zip = new \ZipArchive();

		if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
			$result['error'] = 'error_unzip';
			return $result;
		}

		$info = json_decode((string)$zip->getFromName('install.json'), true);
		$zip->close();

		if (!$info) {
			$result['error'] = 'error_install';
			return $result;
		}

		$result['info'] = $info;

		return $result;
	}


	/*
		Returns the version of the stored package or an empty string. It differs from the version of the
		install record when a new archive has been uploaded and not applied by 'Update files' yet.
	*/
	protected function getStoredPackageVersion(string $code): string {

		$version = '';
		$file    = DIR_STORAGE . 'marketplace/' . $code . '.ocmod.zip';

		if (is_file($file)) {
			$package = $this->readInstallJson($file);

			if (!$package['error'] && isset($package['info']['version'])) {
				$version = (string)$package['info']['version'];
			}
		}

		return $version;
	}


	/*
		Returns the version of the installed package: the version of extension/<code>/install.json or,
		when the file is missing or has no version, the version of the install record.
	*/
	protected function getInstalledVersion(string $code, string $record_version): string {

		$version = $record_version;
		$file    = DIR_EXTENSION . $code . '/install.json';

		if (strpos($code, '/') === false && strpos($code, '\\') === false && $code != '.' && $code != '..' && is_file($file)) {
			$info = json_decode((string)file_get_contents($file), true);

			if (is_array($info) && isset($info['version']) && (string)$info['version'] !== '') {
				$version = (string)$info['version'];
			}
		}

		return $version;
	}


	/*
		Prepares the data of the install record from install.json the same way the Extension Installer does.
	*/
	protected function getInstallData(array $info, string $code): array {

		$keys = ['extension_id', 'extension_download_id', 'name', 'description', 'version', 'author', 'link'];

		foreach ($keys as $key) {
			if (!isset($info[$key])) {
				$info[$key] = '';
			}
		}

		$data = [
			'extension_id'          => 0,
			'extension_download_id' => 0,
			'name'                  => strip_tags($info['name']),
			'description'           => nl2br(strip_tags($info['description'])),
			'code'                  => $code,
			'version'               => $info['version'],
			'author'                => $info['author'],
			'link'                  => $info['link']
		];

		return $data;
	}


	/*
		Replaces the files of an installed package. Returns the error language key and flags for the response.
	*/
	protected function replaceFiles(array $install_info, string $file, array $info): array {

		$result = ['error' => '', 'is_vendor' => false, 'has_ocmod' => false];

		$code     = $install_info['code'];
		$id       = (int)$install_info['extension_install_id'];
		$dir      = DIR_EXTENSION . $code;
		$new_dir  = DIR_EXTENSION . static::NEW_DIR_PREFIX . $code;
		$old_dir  = DIR_EXTENSION . static::OLD_DIR_PREFIX . $code;

		// the classes which are needed after the files are replaced (the library itself may be replaced)
		$this->preloadClasses();

		$this->deleteDirectory($new_dir);
		$this->deleteDirectory($old_dir);

		$zip = new \ZipArchive();

		if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
			$result['error'] = 'error_unzip';
			return $result;
		}

		if (!$this->extractExtensionFiles($zip, $new_dir)) {
			$zip->close();
			$this->deleteDirectory($new_dir);

			$result['error'] = 'error_update_extract';
			return $result;
		}

		$paths         = $this->collectPaths($new_dir, $code);
		$modifications = $this->readModifications($zip);

		$this->keepActiveMarker($dir, $new_dir);

		if (!$this->swapDirectories($dir, $new_dir, $old_dir)) {
			$zip->close();
			$this->deleteDirectory($new_dir);

			$result['error'] = 'error_update_swap';
			return $result;
		}

		// the files outside of the extension directory (image/, system/storage/)
		$old_paths = $this->model_setting_extension->getPathsByExtensionInstallId($id);
		$this->removeOutsideFiles($old_paths);
		$outside_paths = $this->extractOutsideFiles($zip);
		$zip->close();

		$this->model_setting_extension->deletePathsByExtensionInstallId($id);

		foreach (array_merge($paths, $outside_paths) as $path) {
			$this->model_setting_extension->addPath($id, $path);
		}

		$extension_data = $this->getInstallData($info, $code);
		$this->model_setting_extension->editInstall($id, $extension_data);

		$this->syncModifications($id, $modifications);

		$this->invalidateOpcache($paths);
		KamodManager::getInstance()->markKamodCacheInvalid();

		$this->deleteDirectory($old_dir);

		$result['has_ocmod'] = !empty($modifications);
		foreach ($outside_paths as $path) {
			if (substr($path, 0, 15) == 'system/storage/') {
				$result['is_vendor'] = true;
				break;
			}
		}

		return $result;
	}


	/*
		The loader of the library may be asked for these classes after the library files are replaced.
	*/
	protected function preloadClasses(): void {
		class_exists(Directory::class);
		KamodManager::getInstance();
	}


	/*
		Extracts the files of the package which go to the extension directory.
	*/
	protected function extractExtensionFiles(\ZipArchive $zip, string $dir): bool {

		if (!$this->makeDirectory($dir)) {
			return false;
		}

		for ($i = 0; $i < $zip->numFiles; $i++) {
			$source      = $zip->getNameIndex($i);
			$destination = str_replace('\\', '/', $source);

			if (!$this->isExtensionPath($destination)) {
				continue;
			}

			$target = $dir . '/' . $destination;

			if (substr($destination, -1) == '/') {
				if (!$this->makeDirectory($target)) {
					return false;
				}
				continue;
			}

			if (!$this->makeDirectory(dirname($target))) {
				return false;
			}

			$content = $zip->getFromIndex($i);

			if ($content === false || file_put_contents($target, $content) === false) {
				return false;
			}
		}

		return true;
	}


	/*
		Creates a directory with its parents. Returns false when a file with this name exists in the path.
	*/
	protected function makeDirectory(string $dir): bool {

		if (is_dir($dir)) {
			return true;
		}

		$parent = dirname($dir);

		while (!file_exists($parent) && $parent != dirname($parent)) {
			$parent = dirname($parent);
		}

		if (file_exists($dir) || !is_dir($parent)) {
			return false;
		}

		$is_created = mkdir($dir, 0777, true);

		return $is_created;
	}


	/*
		The files of ocmod/, image/ and system/storage/ are not copied to the extension directory. The paths
		with '..' are skipped like the Extension Installer does.
	*/
	protected function isExtensionPath(string $destination): bool {

		if ($destination === '' || $destination[0] == '/' || in_array('..', explode('/', $destination))) {
			return false;
		}

		$skip = ['ocmod/', 'image/', 'system/storage/'];

		foreach ($skip as $prefix) {
			if (substr($destination, 0, strlen($prefix)) == $prefix) {
				return false;
			}
		}

		return true;
	}


	/*
		Returns the path records of the extension directory: the directory itself, its subdirectories and files.
	*/
	protected function collectPaths(string $dir, string $path): array {

		$paths = [$path];

		$names = scandir($dir);

		foreach ($names as $name) {
			if ($name == '.' || $name == '..') {
				continue;
			}

			if (is_dir($dir . '/' . $name)) {
				$paths = array_merge($paths, $this->collectPaths($dir . '/' . $name, $path . '/' . $name));
			} else {
				$paths[] = $path . '/' . $name;
			}
		}

		return $paths;
	}


	/*
		Reads OCMOD modifications (ocmod/*.ocmod.xml) of the package the same way the Extension Installer does.
	*/
	protected function readModifications(\ZipArchive $zip): array {

		$modifications = [];

		for ($i = 0; $i < $zip->numFiles; $i++) {
			$source = $zip->getNameIndex($i);

			if (substr($source, 0, 6) != 'ocmod/' || substr($source, -10) != '.ocmod.xml') {
				continue;
			}

			$xml = $zip->getFromName($source);

			if (!$xml) {
				continue;
			}

			try {
				$dom = new \DOMDocument('1.0', 'UTF-8');
				$dom->loadXml($xml);
			} catch (\Exception $e) {
				$this->log->write(__METHOD__ . ': ' . $source . ': ' . $e->getMessage());
				continue;
			}

			$code = basename($source, '.ocmod.xml');

			$modifications[$code] = [
				'name'        => strip_tags($this->getNodeValue($dom, 'name')),
				'description' => nl2br(strip_tags($this->getNodeValue($dom, 'description'))),
				'code'        => $code,
				'author'      => $this->getNodeValue($dom, 'author'),
				'version'     => $this->getNodeValue($dom, 'version'),
				'link'        => $this->getNodeValue($dom, 'link'),
				'xml'         => $xml
			];
		}

		return $modifications;
	}


	protected function getNodeValue(\DOMDocument $dom, string $tag): string {

		$value = '';

		$node = $dom->getElementsByTagName($tag)->item(0);

		if ($node) {
			$value = $node->nodeValue;
		}

		return $value;
	}


	/*
		Keeps the 'active.kamod' marker: it is created when a module is installed on the Ka Extensions page.
	*/
	protected function keepActiveMarker(string $dir, string $new_dir): void {

		$marker = KamodManager::ACTIVE_KAMOD_FILE;

		if (is_file($dir . '/' . $marker)) {
			copy($dir . '/' . $marker, $new_dir . '/' . $marker);
		}
	}


	/*
		Puts the new directory in place of the old one. The old directory is kept until the update is finished.
	*/
	protected function swapDirectories(string $dir, string $new_dir, string $old_dir): bool {

		$has_old = is_dir($dir);

		if ($has_old && !rename($dir, $old_dir)) {
			return false;
		}

		if (!rename($new_dir, $dir)) {
			if ($has_old) {
				rename($old_dir, $dir);
			}
			return false;
		}

		return true;
	}


	/*
		Returns the full path of a path record which is outside of the extension directory or an empty string.
	*/
	protected function getOutsidePath(string $path): string {

		$full_path = '';

		if (substr($path, 0, 6) == 'image/') {
			$full_path = substr(DIR_IMAGE, 0, -6) . $path;
		} elseif (substr($path, 0, 15) == 'system/storage/') {
			$full_path = DIR_STORAGE . substr($path, 15);
		}

		return $full_path;
	}


	/*
		Deletes the files and empty directories which the old version of the package installed outside of
		the extension directory (unless another package uses them too).
	*/
	protected function removeOutsideFiles(array $old_paths): void {

		rsort($old_paths);

		foreach ($old_paths as $old_path) {
			$full_path = $this->getOutsidePath($old_path['path']);

			if ($full_path === '' || $this->model_setting_extension->getTotalPaths($old_path['path']) > 1) {
				continue;
			}

			if (is_file($full_path)) {
				unlink($full_path);
			} elseif (is_dir($full_path) && count(scandir($full_path)) == 2) {
				rmdir($full_path);
			}
		}
	}


	/*
		Extracts the files of image/ and system/storage/ like the Extension Installer does: existing files are
		not overwritten. Returns the path records of the created directories and files.
	*/
	protected function extractOutsideFiles(\ZipArchive $zip): array {

		$paths = [];

		for ($i = 0; $i < $zip->numFiles; $i++) {
			$source      = $zip->getNameIndex($i);
			$destination = str_replace('\\', '/', $source);

			if ($destination[0] == '/' || in_array('..', explode('/', $destination))) {
				continue;
			}

			$path   = $destination;
			$base   = substr(DIR_IMAGE, 0, -6);
			$prefix = '';

			if (substr($destination, 0, 15) == 'system/storage/') {
				$path   = substr($destination, 15);
				$base   = DIR_STORAGE;
				$prefix = 'system/storage/';
			} elseif (substr($destination, 0, 6) != 'image/') {
				continue;
			}

			$path_new = '';

			foreach (explode('/', dirname($path)) as $directory) {
				$path_new = ($path_new === '') ? $directory : $path_new . '/' . $directory;

				if (!is_dir($base . $path_new . '/') && mkdir($base . $path_new . '/', 0777)) {
					$paths[] = $prefix . $path_new;
				}
			}

			if (substr($source, -1) != '/' && !is_file($base . $path) && file_put_contents($base . $path, $zip->getFromIndex($i)) !== false) {
				$paths[] = $prefix . $path;
			}
		}

		return $paths;
	}


	/*
		Replaces the OCMOD modifications of the package keeping their status. A modification of another
		package with the same code is not touched. New modifications are disabled like after the installation.
	*/
	protected function syncModifications(int $extension_install_id, array $modifications): void {

		$statuses = [];

		foreach ($modifications as $code => $modification) {
			$old = $this->model_setting_modification->getModificationByCode($code);

			if (!$old) {
				$statuses[$code] = 0;
			} elseif ($old['extension_install_id'] == $extension_install_id) {
				$statuses[$code] = (int)$old['status'];
			}
		}

		$this->model_setting_modification->deleteModificationsByExtensionInstallId($extension_install_id);

		foreach ($modifications as $code => $modification) {
			if (!isset($statuses[$code])) {
				continue;
			}

			$modification['extension_install_id'] = $extension_install_id;
			$modification['status']               = $statuses[$code];

			$this->model_setting_modification->addModification($modification);
		}
	}


	/*
		The new files are loaded by php instead of the cached old ones.
	*/
	protected function invalidateOpcache(array $paths): void {

		if (!function_exists('opcache_invalidate')) {
			return;
		}

		foreach ($paths as $path) {
			if (substr($path, -4) == '.php' && is_file(DIR_EXTENSION . $path)) {
				opcache_invalidate(DIR_EXTENSION . $path, true);
			}
		}
	}


	/*
		Deletes a temporary directory. A failure is logged, the update is not stopped by it.
	*/
	protected function deleteDirectory(string $dir): void {

		if (!is_dir($dir)) {
			return;
		}

		try {
			Directory::deleteDirectory($dir);
		} catch (\Throwable $e) {
			$this->log->write(__METHOD__ . ': ' . $e->getMessage());
		}
	}


	/*
		The response of the 'Update files' action. The vendor files are refreshed afterwards when the
		package has files in system/storage/ (the Extension Installer does it for any package).
	*/
	protected function getUpdateResponse(array $result): array {

		$json = [];

		$text = $this->language->get('text_update_files');

		if ($result['has_ocmod']) {
			$text .= ' ' . $this->language->get('text_update_ocmod');
		}

		if ($result['is_vendor'] && method_exists($this, 'vendor')) {
			$json['text'] = $text;
			$json['next'] = str_replace('&amp;', '&', $this->url->link('marketplace/installer.vendor', 'user_token=' . $this->session->data['user_token'], true));
		} else {
			$json['success'] = $text;
		}

		return $json;
	}
}
