<?php

namespace app\common\service;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

class ExcelService
{
    /**
     * 单元格安全写入
     * 背景：以=+-@\t\r开头的字符串写入单元格会被Excel识别为公式（如=cmd|'/c calc'!A1），
     *      导出内容含用户可控数据时打开文件即触发；强制按文本类型写入即可既不显示额外字符也不执行
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet 工作表
     * @param string $coordinate 单元格坐标，如A1
     * @param mixed $value 单元格值
     * @return void
     */
    protected static function setCellSafe($sheet, $coordinate, $value)
    {
        if (is_string($value) && $value !== '' && preg_match('/^[=+\-@\t\r]/', $value)) {
            $sheet->setCellValueExplicit($coordinate, $value, 's');
            return;
        }
        $sheet->setCellValue($coordinate, $value);
    }

    /**
     * 表格数据公式注入净化（供fromArray分支使用：fromArray无按单元格指定类型的能力）
     * 以危险前缀开头的字符串前置单引号转为文本（Excel打开时引号为文本标记不显示）
     * @param mixed $data 表格数据，支持一行数组或多工作表嵌套结构
     * @return mixed
     */
    protected static function sanitizeRows($data)
    {
        if (!is_array($data)) {
            if (is_string($data) && $data !== '' && preg_match('/^[=+\-@\t\r]/', $data)) {
                return "'" . $data;
            }
            return $data;
        }
        foreach ($data as $k => $v) {
            $data[$k] = self::sanitizeRows($v);
        }
        return $data;
    }

    /**
     * 导出excel表格
     * @param array $header 设置表头数据，支持指定工作表，比如['Sheet1' => ['表头1','表头2','表头3']]
     * @param array $data 生成的表格数据，支持指定工作表，比如['Sheet1' => [['数据1','数据2','数据3']]]
     * @param bool $type 文件类型，true为Xlsx，false为Xls，默认为true
     * @param string $fileName 文件名，默认为数据
     * @param string $tpl_file 模板文件路径
     * @param array $startCell 模板文件数据起始单元，['A1','A2',0,0,0,0]，第一个是表头生成起始单元，第二个是数据生成起始单元，第三个是数据每隔多少行插入一条数据，第四个是数据插入多少条数据，第五个是表头横向（0）或纵向（1）插入，第六个是数据横向（0）或纵向（1）插入，支持指定工作表，比如['Sheet1' => ['A1','A2']]
     * @param bool $zip_name ZIP压缩包名称，可使用定时任务删除已下载的压缩包
     * @param bool $export_type 文件导出类型，0为直接导出，1为下载地址，如果设置了$zip_name，此项只为下载地址
     * @return array|string|void array的url为下载地址，string为错误信息，void为直接下载表格
     */
    public static function export($header = [], $data = [], $type = true, $fileName = "数据", $tpl_file = '', $startCell = [], $zip_name = '', $export_type = 1)
    {
        // 实例化类
        if ($tpl_file) {
            $spreadsheet = IOFactory::load($tpl_file);
        } else {
            $spreadsheet = new Spreadsheet();
        }
        // halt($data);
        $key_first = array_key_first($data);
        if (is_string($key_first) && !is_numeric($key_first)) {
            $sheet_i = 0;
            foreach ($data as $k => $v) {
                if ($tpl_file) {
                    // 通过名称获取
                    $sheet = $spreadsheet->getSheetByName($k);
                } else {
                    $sheet = $sheet_i === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet($sheet_i);
                    $sheet->setTitle($k);
                }
                $sheet_i++;
                // 获取对应工作表数据
                if (isset($startCell[$k])) {
                    $newStartCell = $startCell[$k];
                } else {
                    $newStartCell = $startCell;
                }
                if (isset($header[$k])) {
                    $newHeader = $header[$k];
                } else {
                    $newHeader = $header;
                }
                if (isset($data[$k])) {
                    $newData = $data[$k];
                } else {
                    $newData = $data;
                }
                // 生成表头字母
                $letter = [];
                $n = 0;
                $cellLetter = !empty($newStartCell[0]) ? preg_replace('/[0-9]*/', '', $newStartCell[0]) : 'A';
                for ($i = $cellLetter; $i <= 'Z'; $i++) {
                    if ($n < count($newHeader)) {
                        $letter[] = $i;
                    } else {
                        break;
                    }
                    $n++;
                }
                // 循环设置表头数据
                $cellNum = !empty($newStartCell[0]) ? preg_replace('/[A-Z]*/', '', $newStartCell[0]) : '1';
                foreach ($newHeader as $k2 => $v2) {
                    if (!empty($newStartCell[4])) {
                        // 解决长数字自动转科学计数法
                        if (is_numeric($v2) && strlen($v2) > 11) {
                            $sheet->setCellValueExplicit($letter[0] . $cellNum, $v2, 's');
                        }

                        self::setCellSafe($sheet,$letter[0] . $cellNum, $v2);
                        $cellNum++;
                    } else {
                        // 解决长数字自动转科学计数法
                        if (is_numeric($v2) && strlen($v2) > 11) {
                            $sheet->setCellValueExplicit($letter[$k2] . $cellNum, $v2, 's');
                        }

                        self::setCellSafe($sheet,$letter[$k2] . $cellNum, $v2);
                    }
                }
                // 生成数据
                if (!empty($newStartCell[2])) {
                    // 生成表头字母
                    $letter = [];
                    $n = 0;
                    $cellLetter = !empty($newStartCell[1]) ? preg_replace('/[0-9]*/', '', $newStartCell[1]) : 'A';
                    for ($i = $cellLetter; $i <= 'Z'; $i++) {
                        if ($n < count($newData[0])) {
                            $letter[] = $i;
                        } else {
                            break;
                        }
                        $n++;
                    }

                    $cellNumData = !empty($newStartCell[1]) ? preg_replace('/[A-Z]*/', '', $newStartCell[1]) : '2';
                    foreach ($newData as $k2 => $v2) {
                        if (!empty($newStartCell[5])) {
                            foreach ($v2 as $k3 => $v3) {
                                // 解决长数字自动转科学计数法
                                if (is_numeric($v3) && strlen($v3) > 11) {
                                    $sheet->setCellValueExplicit($letter[$k2] . $cellNumData, $v3, 's');
                                }
                                self::setCellSafe($sheet,$letter[$k2] . $cellNumData, $v3);
                            }
                        } else {
                            foreach ($v2 as $k3 => $v3) {
                                // 解决长数字自动转科学计数法
                                if (is_numeric($v3) && strlen($v3) > 11) {
                                    $sheet->setCellValueExplicit($letter[$k3] . $cellNumData, $v3, 's');
                                }
                                self::setCellSafe($sheet,$letter[$k3] . $cellNumData, $v3);
                            }
                        }
                        if (!empty($newStartCell[3])) {
                            if (($k2 + 1) % $newStartCell[3] == 0) {
                                $cellNumData += $newStartCell[2];
                            } else {
                                $cellNumData++;
                            }
                        } else {
                            $cellNumData += $newStartCell[2];
                        }
                    }
                    // halt($newData);
                } else {
                    // fromArray无按单元格指定类型能力，先净化危险前缀值防公式注入
                    $cellData = $newStartCell[1] ?? 'A2';
                    $sheet->fromArray(self::sanitizeRows($newData), null, $cellData);
                }
            }
        } else {
            // 创建sheet
            $sheet = $spreadsheet->getActiveSheet();
            // 生成表头字母
            $letter = [];
            $n = 0;
            $cellLetter = !empty($startCell[0]) ? preg_replace('/[0-9]*/', '', $startCell[0]) : 'A';
            for ($i = $cellLetter; $i <= 'Z'; $i++) {
                if ($n < count($header)) {
                    $letter[] = $i;
                } else {
                    break;
                }
                $n++;
            }
            // 循环设置表头数据
            $cellNum = !empty($startCell[0]) ? preg_replace('/[A-Z]*/', '', $startCell[0]) : '1';
            foreach ($header as $k => $v) {
                // 解决长数字自动转科学计数法
                if (is_numeric($v) && strlen($v) > 11) {
                    $sheet->setCellValueExplicit($letter[$k] . $cellNum, $v, 's');
                }

                self::setCellSafe($sheet,$letter[$k] . $cellNum, $v);
            }
            // 生成数据（fromArray无按单元格指定类型能力，先净化危险前缀值防公式注入）
            $cellData = $startCell[1] ?? 'A2';
            $sheet->fromArray(self::sanitizeRows($data), null, $cellData);
        }
        // 样式设置
        $sheet->getDefaultColumnDimension()->setWidth(12);
        // 设置后缀
        if ($type) {
            $type = "Xlsx";
            $suffix = "xlsx";
        } else {
            $type = "Xls";
            $suffix = "xls";
        }
        // 调用方法执行下载或保存
        $writer = IOFactory::createWriter($spreadsheet, $type);
        // 关闭公式计算
        $writer->setPreCalculateFormulas(false);
        // 导出路径
        $root = public_path();
        $route = config('filesystem.disks.public.url') . '/export/';
        if (strpos($fileName, '/') === false) {
            $route .= date('Ymd') . '/';
        };
        if (!is_dir($root . $route)) {
            mkdir($root . $route, 0777, true);
        }
        if (!$zip_name) {
            if ($export_type) {
                try {
                    // 保存到指定路径
                    $writer->save($root . $route . $fileName . '.' . $suffix);
                } catch (\Throwable $th) {
                    return $th->getMessage();
                }
                return ['url' => $route . $fileName . '.' . $suffix];
            } else {
                // 设置下载
                if ($type) {
                    header("Content-Type:application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
                } else {
                    header("Content-Type:application/vnd.ms-excel");
                }
                // 激活浏览器窗口
                header("Content-Disposition:attachment;filename=$fileName.$suffix");
                //缓存控制
                header("Cache-Control:max-age=0");
                // 数据流
                $writer->save("php://output");
            }
        } else {
            $excelPath = sys_get_temp_dir() . '/' . md5(time() . mt_rand(0, 9) . mt_rand(0, 9) . mt_rand(0, 9) . mt_rand(0, 9) . mt_rand(0, 9)) . '.' . $suffix;
            $writer->save($excelPath);  // 保存临时文件‌
            // 创建ZIP压缩包
            $zip = new \ZipArchive();
            $zipPath = $route . $zip_name . '.zip';
            if ($zip->open($root . $zipPath, \ZipArchive::CREATE) === TRUE) {
                $zip->addFile($excelPath, $fileName . '.' . $suffix);  // 添加文件并重命名‌
                $zip->close();  // 必须显式关闭
            } else {
                return '打开或创建压缩包失败';
            }
            return ['url' => $zipPath];
        }
    }

    /**
     * 导入excel表格
     * @param string $upload_file 导入文件路径
     * @param array $sheets_name 工作表名称
     * @param int $sheets_row 读取行数
     * @param array $sheets_range 读取列范围，比如： ['A','E']（读取A到E的数据，只有一个时就会读取单列数据）
     * @return array|string
     */
    public static function import($upload_file = '', $sheets_name = [], $sheets_row = 1, $sheets_range = [])
    {
        if (!$upload_file && empty($_FILES['file'])) {
            return '未上传excel表格';
        }
        $data = [];
        $upload_file = $upload_file ?: $_FILES['file']['tmp_name'];
        if (!is_file($upload_file)) {
            return '上传文件不存在';
        }
        try {
            // 动态识别文件类型
            $fileType = IOFactory::identify($upload_file);
            $reader = IOFactory::createReader($fileType);

            // 配置优化
            $reader->setReadDataOnly(true);
            if (!empty($sheets_name)) {
                $reader->setLoadSheetsOnly($sheets_name);
            }

            // 加载数据
            $spreadsheet = $reader->load($upload_file);
            if (empty($sheets_name)) {
                $sheets_name = $spreadsheet->getSheetNames();
            }
            for ($i = 0; $i < count($sheets_name); $i++) {
                $spreadsheet->setActiveSheetIndexByName($sheets_name[$i]);
                $sheet = $spreadsheet->getActiveSheet();
                foreach ($sheet->getRowIterator() as $key => $row) {
                    if ($key >= $sheets_row) {
                        $range = 'A' . $row->getRowIndex() . ':Z' . $row->getRowIndex();
                        if (!empty($sheets_range[0])) {
                            $range = $sheets_range[0] . $row->getRowIndex();
                        }
                        if (!empty($sheets_range[1])) {
                            $range .= ':' . $sheets_range[1] . $row->getRowIndex();
                        }
                        $data[$sheets_name[$i]][] = $sheet->rangeToArray($range, '')[0];
                    }
                }
            }
        } catch (\Exception $e) {
            return "读取失败: " . $e->getMessage();
        }
        if (!$data) {
            return '获取失败';
        }
        return $data;
    }

    /**
     * 导入excel表格并添加到数据库
     * @param object $model 执行的模型
     * @param array $fields 添加的字段和对应表头，['name' => '名称']
     * @param string $sheets_name 工作表名称
     * @param int $sheets_row 读取行数
     * @param array $sheets_range 读取列范围，比如： ['A','E']（读取A到E的数据，只有一个时就会读取单列数据）
     * @param string $upload_file 导入文件路径
     * @param bool $repeat 是否过滤重复数据
     * @return bool|string
     */
    public static function importAdd($model, $fields, $sheets_name = 'Sheet1', $sheets_row = 1, $sheets_range = [], $upload_file = '', $repeat = true)
    {
        $rows = self::import($upload_file, [$sheets_name], $sheets_row, $sheets_range);
        if (!is_array($rows)) {
            return $rows;
        }
        $data = [];
        $key = [];
        if (empty($rows[$sheets_name])) {
            return '工作表名称（' . $sheets_name . '）不存在或数据为空';
        }
        foreach ($rows[$sheets_name] as $k => $v) {
            if ($k == 0) {
                foreach ($fields as $v2) {
                    $key[$v2] = array_search($v2, $v);
                }
            } else {
                $data2 = [];
                foreach ($fields as $k2 => $v2) {
                    if (strpos($v2, '日期') !== false || strpos($v2, '时间') !== false) {
                        $data2[$k2] = self::timestamp($v[$key[$v2]]);
                    } else {
                        $data2[$k2] = $v[$key[$v2]];
                    }
                }
                if ($repeat) {
                    $empty = true;
                    $where = [];
                    foreach ($data2 as $k3 => $v3) {
                        $where[] = [$k3, '=', $v3];
                        if ($v3) {
                            $empty = false;
                        }
                    }
                    if ($empty) {
                        continue;
                    }
                    $res = $model->field('id')->where($where)->find();
                    if ($res) {
                        continue;
                    }
                }
                $data[] = $data2;
            }
        }
        if (empty($data)) {
            return '导入数据已存在或为空';
        }
        $res = $model->saveAll($data);
        if ($res) {
            return true;
        } else {
            return '导入失败';
        }
    }

    /**
     * excel表格原始时间转时间戳
     * @param int|string $timeValue 需要转换的内容
     * @return int|string
     */
    public static function timestamp($timeValue)
    {
        if (is_numeric($timeValue)) {
            return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToTimestamp($timeValue, env('APP.DEFAULT_TIMEZONE'));
        } else {
            return $timeValue;
        }
    }
}
