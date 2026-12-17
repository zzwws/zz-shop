<?php

namespace app\common\annotation;

/**
 * 控制器操作节点注解，保留原有名称以兼容现有注解写法。
 * @Annotation
 * @Target({"METHOD","CLASS"})
 */
final class NodeAnotation
{
    /** @Required() @var string */
    public $title;

    /** @Enum({true,false}) @var bool */
    public $auth = true;
}
