<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\File\Exception\FileException;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Delete;
use Drupal\Core\Database\Query\Merge;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Query\Update;
use Drupal\Core\File\FileExists;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\file\FileInterface;
use PHPUnit\Framework\MockObject\MockObject;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\Database\StatementInterface;

require_once __DIR__ . '/../../../../../src/Drupal/constants/file.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/ranked.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/form.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/variable.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/theme.php';

final class FileTest extends TestCase
{
	/**
	 * @var array<string, object>
	 */
	private array $services = [];

	/**
	 * @var string[]
	 */
	private array $paths = [];

	/**
	 * @var array<string, mixed>
	 */
	private array $server = [];

	private ?Request $request = null;

	private string $tempRoot = '';

	protected function setUp(): void
	{
		$this->setUpCore();
		$this->setUpTailCoreA();
	}

	protected function tearDown(): void
	{
		$this->tearDownCore();
		$this->tearDownFile();
		$this->tearDownTailCoreA();
		$this->tearDownTailCoreB();
		$this->tearDownTailFile();
	}

	public function testDrupalBasenameStripsDirectoriesAndSuffix(): void
	{
		$this->assertSame('foo.txt', drupal_basename('public://files/foo.txt'));
		$this->assertSame('c', drupal_basename('a/b/c/'));
		$this->assertSame('foo', drupal_basename('a/b/foo.inc', '.inc'));
	}

	public function testDrupalDirnameAndTempnamDelegateToFileSystem(): void
	{
		$files = $this->createMock(FileSystemInterface::class);
		$files
			->expects($this->once())
			->method('dirname')
			->with('public://a/b.txt')
			->willReturn('public://a');
		$files
			->expects($this->once())
			->method('tempnam')
			->with('public://', 'x')
			->willReturn('public://x1');
		$this->useServices(['file_system' => $files]);

		$this->assertSame('public://a', drupal_dirname('public://a/b.txt'));
		$this->assertSame('public://x1', drupal_tempnam('public://', 'x'));
	}

	public function testUriSchemeIsTheTextBeforeTheSeparator(): void
	{
		$this->assertSame('public', file_uri_scheme('public://a.txt'));
		$this->assertFalse(file_uri_scheme('a.txt'));
	}

	public function testNormalizeTrimsSlashesOnRegisteredSchemes(): void
	{
		$this->useServicesFile(['stream_wrapper_manager' => $this->schemes('public')]);

		$this->assertSame('public://a', file_stream_wrapper_uri_normalize('public:///a//'));
		$this->assertSame('other:///a//', file_stream_wrapper_uri_normalize('other:///a//'));
	}

	public function testValidUriNeedsARegisteredScheme(): void
	{
		$this->useServicesFile(['stream_wrapper_manager' => $this->schemes('public')]);

		$this->assertTrue(file_valid_uri('public://a.txt'));
		$this->assertFalse(file_valid_uri('private://a.txt'));
		$this->assertFalse(file_valid_uri('a.txt'));
	}

	public function testBuildUriUsesTheConfiguredDefaultScheme(): void
	{
		$config = $this->createMock(ImmutableConfig::class);
		$config->method('get')->with('default_scheme')->willReturn('public');
		$configs = $this->createMock(ConfigFactoryInterface::class);
		$configs->method('get')->with('system.file')->willReturn($config);
		$this->useServicesFile([
			'config.factory' => $configs,
			'stream_wrapper_manager' => $this->schemes('public'),
		]);

		$this->assertSame('public://a/b.txt', file_build_uri('/a/b.txt'));
	}

	public function testFileLoadMultipleReturnsDrupalSevenObjects(): void
	{
		$entity = $this->fileEntity(1, 'public://a.txt');
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage
			->method('loadMultiple')
			->with([1])
			->willReturn([1 => $entity]);
		$this->useServicesFile(['entity_type.manager' => $this->etmFor($storage)]);

		$files = file_load_multiple([1]);

		$this->assertEquals(
			(object) [
				'fid' => 1,
				'uid' => 7,
				'filename' => 'a.txt',
				'uri' => 'public://a.txt',
				'filemime' => 'text/plain',
				'filesize' => 5,
				'status' => 1,
				'timestamp' => 1700000000,
			],
			$files[1],
		);
	}

	public function testFileSaveWritesSizeOfAFileEntity(): void
	{
		$path = $this->tmpFile('12345');
		$entity = $this->createMock(FileInterface::class);
		$entity->expects($this->once())->method('setSize')->with(5);
		$entity->expects($this->once())->method('save');
		$entity->method('getFileUri')->willReturn($path);

		$this->assertSame($entity, file_save($entity));
	}

	public function testUsageListGroupsRowsByModuleTypeAndId(): void
	{
		$this->useServicesFile([
			'database' => $this->dbWithSelect([
				(object) ['module' => 'node', 'type' => 'node', 'id' => 3, 'count' => 2],
				(object) ['module' => 'user', 'type' => 'user', 'id' => 9, 'count' => 1],
			]),
		]);

		$this->assertSame(
			['node' => ['node' => [3 => 2]], 'user' => ['user' => [9 => 1]]],
			file_usage_list((object) ['fid' => 1]),
		);
	}

	public function testUsageAddMergesTheCount(): void
	{
		$merge = $this->createMock(Merge::class);
		$merge->method('keys')->willReturnSelf();
		$merge->method('fields')->willReturnSelf();
		$merge->method('expression')->willReturnSelf();
		$merge->expects($this->once())->method('execute');
		$db = $this->createMock(Connection::class);
		$db->expects($this->once())->method('merge')->with('file_usage')->willReturn($merge);
		$this->useServicesFile(['database' => $db]);

		file_usage_add((object) ['fid' => 1], 'node', 'node', 3);
	}

	public function testUsageDeleteDecrementsWhenNoRowIsRemoved(): void
	{
		$delete = $this->createMock(Delete::class);
		$delete->method('condition')->willReturnSelf();
		$delete->method('execute')->willReturn(0);
		$update = $this->createMock(Update::class);
		$update->method('condition')->willReturnSelf();
		$update->method('expression')->willReturnSelf();
		$update->expects($this->once())->method('execute');
		$db = $this->createMock(Connection::class);
		$db->method('delete')->with('file_usage')->willReturn($delete);
		$db->method('update')->with('file_usage')->willReturn($update);
		$this->useServicesFile(['database' => $db]);

		file_usage_delete((object) ['fid' => 1], 'node', 'node', 3);
	}

	public function testFileDeleteRefusesAnInvalidUri(): void
	{
		$messenger = $this->createMock(MessengerInterface::class);
		$messenger->expects($this->once())->method('addError');
		$this->useServicesFile([
			'stream_wrapper_manager' => $this->schemes(),
			'messenger' => $messenger,
		]);
		$this->logger();

		$this->assertFalse(file_delete((object) ['fid' => 1, 'uri' => 'a.txt']));
	}

	public function testFileDeleteReturnsTheUsageListWhileTheFileIsInUse(): void
	{
		$this->useServicesFile([
			'stream_wrapper_manager' => $this->schemes('public'),
			'database' => $this->dbWithSelect([
				(object) ['module' => 'node', 'type' => 'node', 'id' => 3, 'count' => 1],
			]),
		]);

		$this->assertSame(
			['node' => ['node' => [3 => 1]]],
			file_delete((object) ['fid' => 1, 'uri' => 'public://a.txt']),
		);
	}

	public function testFileMoveRefusesAnInvalidDestination(): void
	{
		$this->useServicesFile(['stream_wrapper_manager' => $this->schemes('public')]);
		$this->logger();
		$messenger = $this->createMock(MessengerInterface::class);
		$messenger->expects($this->once())->method('addError');
		$this->useServicesFile(['messenger' => $messenger]);

		$this->assertFalse(file_move((object) ['fid' => 1, 'uri' => 'public://a.txt'], 'a.txt'));
	}

	public function testDestinationRejectsAnInvalidUtf8Name(): void
	{
		$this->expectException(RuntimeException::class);
		file_destination("public://bad\xff.txt", FILE_EXISTS_RENAME);
	}

	public function testDestinationErrorModeRefusesAnExistingFile(): void
	{
		$existing = $this->tmpFile();

		$this->assertFalse(file_destination($existing, FILE_EXISTS_ERROR));
	}

	public function testUnmanagedCopyPassesTheReplaceModeToTheFileSystem(): void
	{
		$fs = $this->createMock(FileSystemInterface::class);
		$fs->expects($this->once())
			->method('copy')
			->with('public://a.txt', 'public://b.txt', FileExists::Replace)
			->willReturn('public://b.txt');
		$this->useServicesFile(['file_system' => $fs]);

		$this->assertSame(
			'public://b.txt',
			file_unmanaged_copy('public://a.txt', 'public://b.txt', FILE_EXISTS_REPLACE),
		);
	}

	public function testUnmanagedCopyShowsAnErrorMessageWhenTheCopyFails(): void
	{
		$fs = $this->createMock(FileSystemInterface::class);
		$fs->method('copy')->willThrowException(new FileException('no such file'));
		$messenger = $this->createMock(MessengerInterface::class);
		$messenger->expects($this->once())->method('addError');
		$this->useServicesFile(['file_system' => $fs, 'messenger' => $messenger]);
		$this->logger();

		$this->assertFalse(file_unmanaged_copy('public://missing.txt', 'public://b.txt'));
	}

	public function testUnmanagedDeleteRemovesAFileAndAcceptsAMissingOne(): void
	{
		$this->logger();
		$file = $this->tmpFile('x');

		$this->assertTrue(file_unmanaged_delete($file));
		$this->assertFileDoesNotExist($file);
		$this->assertTrue(file_unmanaged_delete($file));
	}

	public function testUnmanagedDeleteRefusesADirectory(): void
	{
		$channel = $this->logger();
		$channel->expects($this->once())->method('error');

		$this->assertFalse(file_unmanaged_delete($this->tmpDir()));
	}

	public function testUnmanagedDeleteRecursiveRemovesNestedContents(): void
	{
		$this->logger();
		$dir = $this->tmpDir();
		mkdir($dir . '/sub');
		file_put_contents($dir . '/sub/a.txt', 'a');

		$this->assertTrue(file_unmanaged_delete_recursive($dir));
		$this->assertDirectoryDoesNotExist($dir);
	}

	public function testUnmanagedSaveDataWritesThenMovesTheTemporaryFile(): void
	{
		$temp = $this->tmpFile();
		$fs = $this->createMock(FileSystemInterface::class);
		$fs->method('tempnam')->willReturn($temp);
		$fs->expects($this->once())->method('copy')->willReturn('public://saved.txt');
		$this->useServicesFile(['file_system' => $fs]);

		$this->assertSame(
			'public://saved.txt',
			file_unmanaged_save_data('payload', 'public://saved.txt'),
		);
		$this->assertFileDoesNotExist($temp);
	}

	public function testMimeTypeTriesTheShortestSuffixFirst(): void
	{
		$this->useServicesFile(['stream_wrapper_manager' => $this->schemes()]);
		$both = [
			'mimetypes' => [1 => 'text/x-long', 2 => 'text/x-short'],
			'extensions' => ['tar.gz' => 1, 'gz' => 2],
		];
		$longOnly = ['mimetypes' => [1 => 'text/x-long'], 'extensions' => ['tar.gz' => 1]];

		$this->assertSame('text/x-short', file_get_mimetype('x.tar.gz', $both));
		$this->assertSame('text/x-long', file_get_mimetype('x.tar.gz', $longOnly));
		$this->assertSame('application/octet-stream', file_get_mimetype('x.unknownext', $both));
	}

	public function testMimeTypeDefaultMappingKnowsJpeg(): void
	{
		$this->useServicesFile([
			'stream_wrapper_manager' => $this->schemes(),
			'module_handler' => $this->createMock(ModuleHandlerInterface::class),
		]);

		$this->assertSame('image/jpeg', file_get_mimetype('photo.jpg'));
	}

	public function testUploadMaxSizeIsNeverNegative(): void
	{
		$this->assertGreaterThanOrEqual(0, file_upload_max_size());
	}

	public function testDirectoryTempComesFromTheFileSystem(): void
	{
		$fs = $this->createMock(FileSystemInterface::class);
		$fs->method('getTempDirectory')->willReturn('/var/tmp');
		$this->useServicesFile(['file_system' => $fs]);

		$this->assertSame('/var/tmp', file_directory_temp());
	}

	public function testDrupalMkdirCreatesDirectory(): void
	{
		$path = sys_get_temp_dir() . '/anachron-d7-tail-' . bin2hex(random_bytes(4));
		try {
			self::assertTrue(drupal_mkdir($path, 0775));
			self::assertDirectoryExists($path);
		} finally {
			if (is_dir($path)) {
				rmdir($path);
			}
		}
	}

	public function testDrupalChmodDelegatesToTheFileSystem(): void
	{
		$fileSystem = $this->createMock(FileSystemInterface::class);
		$fileSystem
			->expects($this->once())
			->method('chmod')
			->with('public://a.txt', 0644)
			->willReturn(true);
		$this->useServicesTailCoreB(['file_system' => $fileSystem]);

		$this->assertTrue(drupal_chmod('public://a.txt', 0644));
	}

	public function testDrupalRmdirDelegatesToTheFileSystem(): void
	{
		$fileSystem = $this->createMock(FileSystemInterface::class);
		$fileSystem
			->expects($this->once())
			->method('rmdir')
			->with('public://empty')
			->willReturn(true);
		$this->useServicesTailCoreB(['file_system' => $fileSystem]);

		$this->assertTrue(drupal_rmdir('public://empty'));
	}

	public function testFileStreamWrapperValidSchemeChecksTheRegisteredClass(): void
	{
		$manager = $this->createMock(StreamWrapperManagerInterface::class);
		$manager
			->method('getClass')
			->willReturnMap([
				['public', \Drupal\Core\StreamWrapper\PublicStream::class],
				['nothing', false],
			]);
		$this->services(['stream_wrapper_manager' => $manager]);
		$this->assertTrue(file_stream_wrapper_valid_scheme('public'));
		$this->assertFalse(file_stream_wrapper_valid_scheme('nothing'));
	}

	public function testFileStreamWrapperGetInstanceBySchemeIsFalseForUnknownScheme(): void
	{
		$manager = $this->createMock(StreamWrapperManagerInterface::class);
		$manager->method('getClass')->with('nothing')->willReturn(false);
		$this->services(['stream_wrapper_manager' => $manager]);
		$this->assertFalse(file_stream_wrapper_get_instance_by_scheme('nothing'));
	}

	public function testFileEnsureHtaccessDelegatesToTheWriter(): void
	{
		$writer = $this->createMock(\Drupal\Core\File\HtaccessWriterInterface::class);
		$writer->expects($this->once())->method('ensure');
		$this->services(['file.htaccess_writer' => $writer]);
		file_ensure_htaccess();
	}

	public function testFileSpaceUsedSumsPermanentFilesForOneUser(): void
	{
		$select = $this->createMock(Select::class);
		$select->expects($this->exactly(2))->method('condition')->willReturnSelf();
		$select->method('addExpression')->willReturnSelf();
		$statement = $this->createMock(StatementInterface::class);
		$statement->method('fetchField')->willReturn('42');
		$select->method('execute')->willReturn($statement);
		$database = $this->createMock(Connection::class);
		$database->method('select')->with('file_managed', 'f')->willReturn($select);
		$this->services(['database' => $database]);
		$this->assertSame('42', file_space_used(5));
	}

	public function testFileValidateRejectsPhpFileNames(): void
	{
		$this->services([
			'state' => $this->state([]),
			'module_handler' => $this->moduleHandlerReturningEmpty(),
		]);
		$file = (object) ['filename' => 'shell.php'];
		$errors = file_validate($file);
		$this->assertCount(1, $errors);
	}

	public function testFileCopyRejectsAnInvalidDestination(): void
	{
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$loggerFactory = $this->createMock(
			\Drupal\Core\Logger\LoggerChannelFactoryInterface::class,
		);
		$loggerFactory->method('get')->willReturn($logger);
		$messenger = $this->createMock(\Drupal\Core\Messenger\MessengerInterface::class);
		$messenger->expects($this->once())->method('addMessage');
		$messenger->method('all')->willReturn([]);
		$this->services([
			'logger.factory' => $loggerFactory,
			'messenger' => $messenger,
		]);
		$source = (object) ['uri' => 'public://a.txt', 'fid' => 1];
		$this->assertFalse(file_copy($source, 'no-scheme-here'));
	}

	protected function setUpCore(): void
	{
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		unset($GLOBALS['theme'], $GLOBALS['theme_key']);
	}

	protected function tearDownCore(): void
	{
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		drupal_page_is_cacheable(true);
	}

	public function testFileCreateHtaccessDeniesAccessOnlyForPrivateDirectories(): void
	{
		$files = $this->createMock(FileSystemInterface::class);
		$files->method('chmod')->willReturn(true);
		$this->useServices(['file_system' => $files]);
		$private = sys_get_temp_dir() . '/' . uniqid('htaccess-private', true);
		$public = sys_get_temp_dir() . '/' . uniqid('htaccess-public', true);
		mkdir($private);
		mkdir($public);
		file_create_htaccess($private, true);
		file_create_htaccess($public, false);
		$private_rules = file_get_contents($private . '/.htaccess');
		$public_rules = file_get_contents($public . '/.htaccess');
		$this->assertStringContainsString('Require all denied', $private_rules);
		$this->assertStringNotContainsString('Require all denied', $public_rules);
		$this->assertStringContainsString(
			'SetHandler Drupal_Security_Do_Not_Remove_See_SA_2006_006',
			$public_rules,
		);
		unlink($private . '/.htaccess');
		unlink($public . '/.htaccess');
		rmdir($private);
		rmdir($public);
	}

	public function testFileValidateExtensionsRejectsANameWithoutAnAllowedExtension(): void
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translate')
			->willReturnCallback(
				static fn(string $string, array $args = [], array $options = []): string => strtr(
					$string,
					$args,
				),
			);
		$this->useServices(['string_translation' => $translation]);
		$this->assertSame(
			[],
			file_validate_extensions((object) ['filename' => 'photo.PNG'], 'png jpg'),
		);
		$this->assertCount(
			1,
			file_validate_extensions((object) ['filename' => 'photo.exe'], 'png jpg'),
		);
	}

	public function testFileValidateRejectsAFileWhenAValidatorFunctionIsMissing(): void
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translate')
			->willReturnCallback(
				static fn(string $string, array $args = [], array $options = []): string => strtr(
					$string,
					$args,
				),
			);
		$this->services([
			'string_translation' => $translation,
			'state' => $this->state([]),
			'module_handler' => $this->moduleHandlerReturningEmpty(),
		]);
		$file = (object) ['filename' => 'photo.png', 'filesize' => 10];
		$this->assertCount(1, file_validate($file, ['no_such_validator_function' => [1]]));
		$this->assertSame([], file_validate($file, ['file_validate_name_length' => []]));
	}

	public function testFileValidateSizeComparesTheFileToTheLimit(): void
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translate')
			->willReturnCallback(
				static fn(string $string, array $args = [], array $options = []): string => strtr(
					$string,
					$args,
				),
			);
		$this->useServices(['string_translation' => $translation]);
		$file = (object) ['filename' => 'big.bin', 'filesize' => 2048];
		$this->assertCount(1, file_validate_size($file, 1024));
		$this->assertSame([], file_validate_size($file, 4096));
		$this->assertSame([], file_validate_size($file, 0));
	}

	public function testFileValidateNameLengthRejectsEmptyAndOverlongNames(): void
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translate')
			->willReturnCallback(
				static fn(string $string, array $args = [], array $options = []): string => strtr(
					$string,
					$args,
				),
			);
		$this->useServices(['string_translation' => $translation]);
		$this->assertCount(1, file_validate_name_length((object) ['filename' => '']));
		$this->assertCount(
			1,
			file_validate_name_length((object) ['filename' => str_repeat('a', 241)]),
		);
		$this->assertSame([], file_validate_name_length((object) ['filename' => 'ok.txt']));
	}

	public function testMoveUploadedFileReturnsFalseForAFilePhpDidNotUpload(): void
	{
		$files = $this->createMock(FileSystemInterface::class);
		$files->method('realpath')->willReturn(false);
		$this->useServices(['file_system' => $files]);
		$this->assertFalse(
			drupal_move_uploaded_file(
				sys_get_temp_dir() . '/not-uploaded',
				sys_get_temp_dir() . '/dest',
			),
		);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		Drupal::setContainer($container);
	}

	protected function tearDownFile(): void
	{
		foreach (array_reverse($this->paths) as $path) {
			is_dir($path) ? rmdir($path) : @unlink($path);
		}
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServicesFile(array $services): void
	{
		$this->services = array_merge($this->services, $services);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(function (string $id) {
			if (!array_key_exists($id, $this->services)) {
				throw new RuntimeException("no test service $id");
			}
			return $this->services[$id];
		});
		\Drupal::setContainer($container);
	}

	private function schemes(string ...$valid): StreamWrapperManagerInterface
	{
		$manager = $this->createMock(StreamWrapperManagerInterface::class);
		$manager
			->method('isValidScheme')
			->willReturnCallback(fn($scheme) => in_array($scheme, $valid, true));
		$manager->method('getViaUri')->willReturn(null);
		return $manager;
	}

	private function logger(): LoggerChannelInterface&MockObject
	{
		$channel = $this->createMock(LoggerChannelInterface::class);
		$factory = $this->createMock(LoggerChannelFactoryInterface::class);
		$factory->method('get')->willReturn($channel);
		$this->useServicesFile(['logger.factory' => $factory]);
		return $channel;
	}

	private function tmpFile(string $contents = ''): string
	{
		$path = tempnam(sys_get_temp_dir(), 'd7file');
		file_put_contents($path, $contents);
		$this->paths[] = $path;
		return $path;
	}

	private function tmpDir(): string
	{
		$path = sys_get_temp_dir() . '/' . uniqid('d7dir', true);
		mkdir($path);
		$this->paths[] = $path;
		return $path;
	}

	private function fileEntity(int $fid, string $uri): FileInterface&MockObject
	{
		$entity = $this->createMock(FileInterface::class);
		$entity->method('id')->willReturn($fid);
		$entity->method('getFileUri')->willReturn($uri);
		$entity->method('getFilename')->willReturn('a.txt');
		$entity->method('getMimeType')->willReturn('text/plain');
		$entity->method('getSize')->willReturn(5);
		$entity->method('get')->willReturnCallback(
			fn(string $field) => (object) match ($field) {
				'uid' => ['target_id' => 7],
				'status' => ['value' => 1],
				default => ['value' => 1700000000],
			},
		);
		return $entity;
	}

	private function selectQuery(array $rows): SelectInterface&MockObject
	{
		$query = $this->createMock(SelectInterface::class);
		$query->method('fields')->willReturnSelf();
		$query->method('condition')->willReturnSelf();
		$query->method('execute')->willReturn($rows);
		return $query;
	}

	private function etmFor(EntityStorageInterface $storage): EntityTypeManagerInterface
	{
		$etm = $this->createMock(EntityTypeManagerInterface::class);
		$etm->method('getStorage')->willReturn($storage);
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository->method('getEntityTypeFromClass')->willReturn('file');
		$this->services['entity_type.repository'] = $repository;
		return $etm;
	}

	/**
	 * @param array<int, object> $rows
	 */
	private function dbWithSelect(array $rows): Connection
	{
		$db = $this->createMock(Connection::class);
		$db->method('select')->with('file_usage')->willReturn($this->selectQuery($rows));
		return $db;
	}

	protected function setUpTailCoreA(): void
	{
		$this->server = $_SERVER;
		$this->container([]);
	}

	protected function tearDownTailCoreA(): void
	{
		$_SERVER = $this->server;
		drupal_save_session(true);
		LegacyPageState::reset();
		unset(
			$GLOBALS['timers'],
			$_GET['order'],
			$_GET['sort'],
			$_GET['q'],
			$_GET['page'],
			$_POST['form_build_id'],
		);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$this->request ??= Request::create('/');
		$requestStack = new RequestStack();
		$requestStack->push($this->request);
		$services += [
			'request_stack' => $requestStack,
			'state' => new class {
				public function get($name, $default = null)
				{
					return $default;
				}
			},
			'config.factory' => new class {
				public function get($name)
				{
					return new class {
						public function get($key)
						{
							return null;
						}
					};
				}
			},
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id] ?? null);
		Drupal::setContainer($container);
	}

	protected function tearDownTailCoreB(): void
	{
		\Drupal::unsetContainer();
		parent::tearDown();
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServicesTailCoreB(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	protected function tearDownTailFile(): void
	{
		if ($this->tempRoot !== '') {
			@unlink($this->tempRoot . '/config/install/image.style.anachron_tail.yml');
			@rmdir($this->tempRoot . '/config/install');
			@rmdir($this->tempRoot . '/config');
			@rmdir($this->tempRoot);
		}
	}

	/**
	 * @param array<string, object> $services
	 */
	private function services(array $services): void
	{
		$services['string_translation'] ??= $this->translation();
		$services['entity_type.repository'] ??= $this->entityTypeRepository();
		$container = $this->createMock(ContainerInterface::class);
		$container
			->method('has')
			->willReturnCallback(static fn(string $id): bool => isset($services[$id]));
		$container
			->method('get')
			->willReturnCallback(
				static fn(string $id): object => $services[$id] ??
					throw new \LogicException('No service ' . $id),
			);
		\Drupal::setContainer($container);
	}

	private function entityTypeRepository(): EntityTypeRepositoryInterface
	{
		$types = [
			'Drupal\image\Entity\ImageStyle' => 'image_style',
			'Drupal\field\Entity\FieldStorageConfig' => 'field_storage_config',
			'Drupflare\Anachron\Drupal\Entity\Role' => 'user_role',
			'Drupal\file\Entity\File' => 'file',
		];
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository
			->method('getEntityTypeFromClass')
			->willReturnCallback(static fn(string $class): string => $types[$class] ?? 'node');
		return $repository;
	}

	private function translation(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translate')
			->willReturnCallback(
				static fn(string $string, array $args = [], array $options = []): string => strtr(
					$string,
					$args,
				),
			);
		return $translation;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function state(array $values): object
	{
		$state = $this->createMock(\Drupal\Core\State\StateInterface::class);
		$state
			->method('get')
			->willReturnCallback(
				static fn(string $key, mixed $default = null): mixed => $values[$key] ?? $default,
			);
		return $state;
	}

	private function moduleHandlerReturningEmpty(): object
	{
		$handler = $this->createMock(\Drupal\Core\Extension\ModuleHandlerInterface::class);
		$handler->method('invokeAll')->willReturn([]);
		return $handler;
	}
}
