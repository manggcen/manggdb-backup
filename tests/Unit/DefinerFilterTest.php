<?php

namespace Manggcen\ManggdbBackup\Tests\Unit;

use Manggcen\ManggdbBackup\Support\DefinerFilter;
use PHPUnit\Framework\TestCase;

class DefinerFilterTest extends TestCase
{
    private const SQL = "/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */\n"
        ."/*!50003 CREATE*/ /*!50017 DEFINER=`app`@`%`*/ /*!50003 TRIGGER t BEFORE INSERT ON x FOR EACH ROW SET NEW.a = 1 */;;\n"
        ."CREATE DEFINER=`root`@`10.0.0.%` PROCEDURE `p`()\n"
        ."CREATE DEFINER=root@localhost FUNCTION f() RETURNS INT RETURN 1\n"
        ."INSERT INTO `notes` VALUES (1,' DEFINER=`root`@`localhost` tetap utuh');\n"
        .'SELECT 1';

    public function test_rs4_definer_dibuang_kecuali_di_baris_data(): void
    {
        $out = implode('', iterator_to_array(DefinerFilter::stream([self::SQL]), false));

        $this->assertStringNotContainsString('DEFINER=`root`@`localhost` SQL', $out);
        $this->assertStringNotContainsString('`app`@', $out);
        $this->assertStringNotContainsString('10.0.0.%', $out);
        $this->assertStringNotContainsString('DEFINER=root@localhost', $out);
        $this->assertStringContainsString('SQL SECURITY DEFINER', $out);
        $this->assertStringContainsString('CREATE PROCEDURE `p`()', $out);
        $this->assertStringContainsString("' DEFINER=`root`@`localhost` tetap utuh'", $out, 'isi tabel tidak diubah');
        $this->assertStringEndsWith('SELECT 1', $out);
    }

    public function test_hasil_sama_walau_dipotong_di_tengah_baris(): void
    {
        $whole = implode('', iterator_to_array(DefinerFilter::stream([self::SQL]), false));

        foreach ([1, 3, 7, 50] as $size) {
            $pieces = str_split(self::SQL, $size);
            $this->assertSame($whole, implode('', iterator_to_array(DefinerFilter::stream($pieces), false)), "potongan {$size} byte");
        }
    }

    /** BK6: baris data dump PHP diawali "(" dan tidak boleh ikut diubah. */
    public function test_bk6_baris_data_dump_php_tidak_diubah(): void
    {
        $sql = "INSERT INTO `log_sql` (`id`, `isi`) VALUES\n"
            ."(1,'ALTER DEFINER=`root`@`localhost` VIEW v'),\n"
            ."(2,' DEFINER=`app`@`%` SQL SECURITY DEFINER');\n";

        $out = implode('', iterator_to_array(DefinerFilter::stream([$sql]), false));

        $this->assertSame($sql, $out);
    }
}
