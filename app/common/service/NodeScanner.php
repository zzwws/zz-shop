<?php

namespace app\common\service;

use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;
use Doctrine\Common\Annotations\AnnotationReader;

/**
 * 从控制器注解生成与现有权限节点一致的清单。
 */
class NodeScanner
{
    /** 保存扫描根目录和对应命名空间，避免扫描范围依赖当前应用。 */
    public function __construct(private string $dir, private string $namespacePrefix)
    {
    }

    /** 获取控制器及其操作节点，保留原扫描器的顺序和字段。 */
    public function getNodelist(): array
    {
        $nodes = [];
        $controllers = $this->getControllerList();
        if (!$controllers) {
            return $nodes;
        }
        $reader = new AnnotationReader();
        foreach ($controllers as $format => $controller) {
            $class = new \ReflectionClass($controller);
            $actions = [];
            foreach ($class->getMethods() as $method) {
                $annotation = $reader->getMethodAnnotation($method, NodeAnotation::class);
                if (!empty($annotation->title)) {
                    $actions[] = [
                        'node' => $format . '/' . $method->name,
                        'title' => $annotation->title,
                        'is_auth' => !empty($annotation->auth) ? $annotation->auth : false,
                        'type' => 2,
                    ];
                }
            }
            if ($actions) {
                $annotation = $reader->getClassAnnotation($class, ControllerAnnotation::class);
                $nodes[] = [
                    'node' => $format,
                    'title' => !empty($annotation->title) ? $annotation->title : null,
                    'is_auth' => !empty($annotation->auth) ? $annotation->auth : false,
                    'type' => 1,
                ];
                $nodes = array_merge($nodes, $actions);
            }
        }
        return $nodes;
    }

    /** 获取控制器节点名到完整类名的映射。 */
    public function getControllerList(): array
    {
        return $this->readControllerFiles($this->dir);
    }

    /** 按原有目录遍历和驼峰转换规则生成控制器节点名。 */
    private function readControllerFiles(string $path): array
    {
        $list = [];
        // 同时识别 Windows 和 Unix 分隔符，节点名始终使用点分目录。
        $relative = trim(substr($path, strlen(rtrim($this->dir, '/\\'))), '/\\');
        $middleDir = $relative !== '' ? str_replace('/', '\\', str_replace('\\', '/', $relative)) . '\\' : '';
        foreach (scandir($path) as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            if (is_dir($path . DIRECTORY_SEPARATOR . $file)) {
                $list = array_merge($this->readControllerFiles($path . DIRECTORY_SEPARATOR . $file), $list);
                continue;
            }
            $parts = explode('.', $file);
            if (count($parts) !== 2 || end($parts) !== 'php') {
                continue;
            }
            $className = str_replace('.php', '', $file);
            $name = preg_replace_callback('/([A-Z]{1})/', static function ($matches) {
                return '_' . strtolower($matches[0]);
            }, lcfirst($className));
            $format = ($middleDir ? str_replace('\\', '.', $middleDir) : '') . $name;
            $list[$format] = $this->namespacePrefix . '\\' . $middleDir . $className;
        }
        return $list;
    }
}
