<?php

namespace app\common\annotation;

/**
 * 控制器节点注解。
 * @Annotation
 * @Target("CLASS")
 */
final class ControllerAnnotation
{
    /** @Required() @var string */
    public $title = '';

    /** @Enum({true,false}) @var bool */
    public $auth = true;
}
