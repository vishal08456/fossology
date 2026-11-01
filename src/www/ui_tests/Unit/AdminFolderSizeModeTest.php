<?php
/*
 SPDX-FileCopyrightText: © Fossology contributors
 SPDX-License-Identifier: GPL-2.0-only
*/

use Fossology\Lib\Dao\FolderDao;
use Fossology\Lib\Dao\UploadDao;
use Fossology\Lib\Test\TestPgDb;
use Mockery as M;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class AdminFolderSizeModeTest extends \PHPUnit\Framework\TestCase
{
  private $testDb;
  private $dbManager;
  private $dashboard;
  private $uploadDao;

  protected function setUp(): void
  {
    $this->testDb = new TestPgDb('foldersizemodetest');
    $this->dbManager = &$this->testDb->getDbManager();
    $this->testDb->createPlainTables([
      'folder', 'foldercontents', 'pfile', 'upload', 'upload_clearing'
    ]);
    $this->testDb->createConstraints([
      'folder_pkey', 'foldercontents_pkey', 'pfile_pkey', 'upload_pkey_idx',
      'upload_clearing_pkey'
    ]);

    if (!class_exists('size_dashboard', false)) {
      $GLOBALS['SysConf'] = ['auth' => ['GroupId' => 1]];
      $GLOBALS['Plugins'] = [];
      $GLOBALS['container'] = new class {
        public function get($name)
        {
          return new \stdClass();
        }
      };

      $srcDir = dirname(dirname(dirname(__DIR__)));
      require_once($srcDir . '/lib/php/Plugin/FO_Plugin.php');
      require_once($srcDir . '/lib/php/common-plugin.php');
      require_once($srcDir . '/lib/php/common-ui.php');
      require_once($srcDir . '/www/ui/admin-folder-size.php');
    }

    $this->dashboard = (new \ReflectionClass('size_dashboard'))
      ->newInstanceWithoutConstructor();
    $this->setDashboardProperty('dbManager', $this->dbManager);
    $this->uploadDao = M::mock(UploadDao::class);
    $this->uploadDao->shouldReceive('getClearingDurationsBatch')
      ->andReturn([]);
    $this->setDashboardProperty('uploadDao', $this->uploadDao);
  }

  protected function tearDown(): void
  {
    M::close();
    $this->testDb->fullDestruct();
    $this->testDb = null;
    $this->dbManager = null;
  }

  public function testFolderModeCollisionIsExcludedFromDashboard()
  {
    $selectedFolderId = $this->insertCollisionFixture();

    [$uploadRows, $folderSize] =
      $this->dashboard->getFolderAndUploadSize($selectedFolderId);
    preg_match_all("~<tr><td align='left'>([0-9]+)</td>~", $uploadRows, $matches);

    $this->assertSame(['8'], $matches[1]);
    $this->assertSame(HumanSize(40), $folderSize);
  }

  public function testFolderModeCollisionIsExcludedFromExport()
  {
    $selectedFolderId = $this->insertCollisionFixture();

    $exportData = $this->getExportData($selectedFolderId);

    $this->assertCount(1, $exportData);
    $this->assertSame(
      [8],
      array_map('intval', array_column($exportData, 'uploadid'))
    );
    $this->assertSame(40, (int) $exportData[0]['size']);
  }

  public function testCompositeModeIsExcludedFromDashboard()
  {
    $selectedFolderId = $this->insertCompositeModeFixture();

    [$uploadRows, $folderSize] =
      $this->dashboard->getFolderAndUploadSize($selectedFolderId);
    preg_match_all("~<tr><td align='left'>([0-9]+)</td>~", $uploadRows, $matches);

    $this->assertSame(['8'], $matches[1]);
    $this->assertSame(HumanSize(40), $folderSize);
  }

  public function testCompositeModeIsExcludedFromExport()
  {
    $selectedFolderId = $this->insertCompositeModeFixture();

    $exportData = $this->getExportData($selectedFolderId);

    $this->assertCount(1, $exportData);
    $this->assertSame(
      [8],
      array_map('intval', array_column($exportData, 'uploadid'))
    );
    $this->assertSame(40, (int) $exportData[0]['size']);
  }

  private function insertCollisionFixture()
  {
    $selectedFolderId = 900;
    $childFolderId = 7;
    $collidingUploadId = 7;
    $otherFolderId = 901;
    $directUploadId = 8;

    foreach ([
      [$selectedFolderId, 'selected-folder'],
      [$childFolderId, 'child-folder'],
      [$otherFolderId, 'other-folder']
    ] as [$folderId, $folderName]) {
      $this->dbManager->insertTableRow('folder', [
        'folder_pk' => $folderId,
        'folder_name' => $folderName
      ]);
    }

    $this->dbManager->insertTableRow('pfile', [
      'pfile_pk' => 11, 'pfile_size' => 900
    ]);
    $this->dbManager->insertTableRow('pfile', [
      'pfile_pk' => 12, 'pfile_size' => 40
    ]);

    $this->dbManager->insertTableRow('upload', [
      'upload_pk' => $collidingUploadId,
      'upload_filename' => 'unrelated-colliding-upload',
      'pfile_fk' => 11
    ]);
    $this->dbManager->insertTableRow('upload', [
      'upload_pk' => $directUploadId,
      'upload_filename' => 'direct-upload',
      'pfile_fk' => 12
    ]);

    foreach ([
      [1, $selectedFolderId, FolderDao::MODE_FOLDER, $childFolderId],
      [2, $otherFolderId, FolderDao::MODE_UPLOAD, $collidingUploadId],
      [3, $selectedFolderId, FolderDao::MODE_UPLOAD, $directUploadId]
    ] as [$rowId, $parentId, $mode, $childId]) {
      $this->dbManager->insertTableRow('foldercontents', [
        'foldercontents_pk' => $rowId,
        'parent_fk' => $parentId,
        'foldercontents_mode' => $mode,
        'child_id' => $childId
      ]);
    }

    foreach ([$collidingUploadId, $directUploadId] as $uploadId) {
      $this->dbManager->insertTableRow('upload_clearing', [
        'upload_fk' => $uploadId,
        'group_fk' => 10
      ]);
    }

    return $selectedFolderId;
  }

  private function insertCompositeModeFixture()
  {
    $selectedFolderId = $this->insertCollisionFixture();

    $this->dbManager->insertTableRow('pfile', [
      'pfile_pk' => 13, 'pfile_size' => 60
    ]);
    $this->dbManager->insertTableRow('upload', [
      'upload_pk' => 9,
      'upload_filename' => 'composite-mode-upload',
      'pfile_fk' => 13
    ]);
    $this->dbManager->insertTableRow('foldercontents', [
      'foldercontents_pk' => 4,
      'parent_fk' => $selectedFolderId,
      'foldercontents_mode' => FolderDao::MODE_FOLDER | FolderDao::MODE_UPLOAD,
      'child_id' => 9
    ]);
    $this->dbManager->insertTableRow('upload_clearing', [
      'upload_fk' => 9,
      'group_fk' => 10
    ]);

    return $selectedFolderId;
  }

  private function getExportData($folderId)
  {
    $method = new \ReflectionMethod($this->dashboard, 'getExportData');
    $method->setAccessible(true);
    return $method->invoke($this->dashboard, $folderId);
  }

  private function setDashboardProperty($propertyName, $value): void
  {
    $property = new \ReflectionProperty($this->dashboard, $propertyName);
    $property->setAccessible(true);
    $property->setValue($this->dashboard, $value);
  }
}
