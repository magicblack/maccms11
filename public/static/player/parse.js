// sandbox 保留 v10 的 allow-same-origin + allow-scripts（第三方解析页需要）；
// 另补 allow= 供移动端 Permissions Policy 放行 autoplay/fullscreen。
// 不加 allow-presentation：会扩大沙箱面，播放不需要 Presentation API。
MacPlayer.Html = '<iframe width="100%" height="100%" src="'+MacPlayer.Parse + MacPlayer.PlayUrl+'" frameborder="0" border="0" marginwidth="0" marginheight="0" scrolling="no" allow="autoplay; fullscreen; encrypted-media; picture-in-picture" allowfullscreen="allowfullscreen" mozallowfullscreen="mozallowfullscreen" msallowfullscreen="msallowfullscreen" oallowfullscreen="oallowfullscreen" webkitallowfullscreen="webkitallowfullscreen" sandbox="allow-same-origin allow-forms allow-scripts"></iframe>';
MacPlayer.Show();
