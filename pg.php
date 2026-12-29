<?php
// The file cluster on the table as Exponential creates it on PostgreSQL: "expired" is a smallint.
require 'vendor/autoload.php';
$db = Doctrine\DBAL\DriverManager::getConnection(['url' => getenv('PG')]);
$db->executeStatement("CREATE TEMPORARY TABLE ezdfsfile (name_hash varchar(34) PRIMARY KEY, name text NOT NULL, name_trunk text NOT NULL, datatype varchar(255) NOT NULL, scope varchar(25) NOT NULL DEFAULT '', size bigint NOT NULL DEFAULT 0, mtime integer NOT NULL DEFAULT 0, expired smallint NOT NULL DEFAULT 0, status smallint NOT NULL DEFAULT 0)");
$handler = new eZ\Publish\Core\IO\IOMetadataHandler\LegacyDFSCluster($db);
$file = new eZ\Publish\SPI\IO\BinaryFileCreateStruct();
$file->id = 'images/a.png';
$file->mimeType = 'image/png';
$file->size = 123;
$file->mtime = new DateTime('@1307155200');
$handler->create($file);
$found = $handler->exists('images/a.png') && $handler->load('images/a.png')->size == 123 && $handler->getMimeType('images/a.png') === 'image/png';
$db->executeStatement('UPDATE ezdfsfile SET expired = 1');
$hidden = !$handler->exists('images/a.png');
echo $found ? "found\n" : "NOT FOUND\n", $hidden ? "an expired file is not found\n" : "AN EXPIRED FILE IS FOUND\n";
exit($found && $hidden ? 0 : 1);
