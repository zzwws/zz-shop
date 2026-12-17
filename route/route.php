<?php
use think\facade\Route;

// Route::miss(function () {
//     $appRequest = request()->pathinfo();
//     if ($appRequest === null) {
//         $appName = '';
//     } else {
//         $appRequest = str_replace('//', '/', $appRequest);
//         $appName = explode('/', $appRequest)[0] ?? '';
//     }
//     switch (strtolower($appName)) {
//         case 'admin':
//             return view(app()->getRootPath() . 'public' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'index.html');
//         case 'home':
//             if (request()->isMobile()) {
//                 return redirect(app()->route->buildUrl('/'));
//             } else {
//                 return view(app()->getRootPath() . 'public' . DIRECTORY_SEPARATOR . 'home' . DIRECTORY_SEPARATOR . 'index.html');
//             }
//         case 'kefu':
//             return view(app()->getRootPath() . 'public' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'index.html');
//         case 'pages':
//             return view(app()->getRootPath() . 'public' .DIRECTORY_SEPARATOR . 'index.html');
//         default:
//             if (!request()->isMobile() && is_dir(app()->getRootPath() . 'public' . DIRECTORY_SEPARATOR . 'home') && !request()->get('type')) {
//                 return view(app()->getRootPath() . 'public' . DIRECTORY_SEPARATOR . 'home' . DIRECTORY_SEPARATOR . 'index.html');
//             } else {
//                 return view(app()->getRootPath() . 'public' . DIRECTORY_SEPARATOR . 'index.html');
//             }
//     }
// });

// Route::any('blog/:id','Blog/read');

// Route::any('blog/:id','\app\index\service\Blog@read');

// Route::redirect('blog/:id', 'http://blog.thinkphp.cn/read/:id', 302);

// Route::view('hello/:name', 'index/hello');