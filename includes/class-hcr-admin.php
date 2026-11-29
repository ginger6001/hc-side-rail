<?php
/**
 * Settings screen. One page, no AJAX, no framework: every action is a normal
 * POST that writes the option and redirects, so a half-saved state is not
 * possible and the back button behaves.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HCR_Admin {

	const SLUG = 'hc-side-rail';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_hcr_export', array( __CLASS__, 'export' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( HCR_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_media();
	}

	/**
	 * Top-level menu on purpose: buried under Settings it was hard to find.
	 */
	public static function menu() {
		add_menu_page(
			'Side Rail',
			'Side Rail',
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'page' ),
			'dashicons-align-pull-right',
			58
		);
	}

	public static function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( self::url() ) . '">设置</a>'
		);
		return $links;
	}

	private static function url( $args = array() ) {
		return add_query_arg(
			array_merge( array( 'page' => self::SLUG ), $args ),
			admin_url( 'admin.php' )
		);
	}

	private static function redirect( $args = array() ) {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Pulls a whole config out of any array shaped like the POST body, so the
	 * importer and the form share one sanitiser.
	 */
	private static function read_input( $src ) {
		$pick = static function ( $key, $allowed, $fallback ) use ( $src ) {
			$value = isset( $src[ $key ] ) ? sanitize_text_field( (string) $src[ $key ] ) : '';
			return in_array( $value, $allowed, true ) ? $value : $fallback;
		};

		$collapse_color = isset( $src['collapse_color'] ) ? sanitize_hex_color( $src['collapse_color'] ) : '';
		if ( ! $collapse_color ) {
			$collapse_color = '#1972F5';
		}

		$collapse_keys = array_keys( HCR_Rail::collapse_icons() );

		$config = array(
			'position'       => $pick( 'position', array( 'right', 'left' ), 'right' ),
			'offset_x'       => isset( $src['offset_x'] ) ? min( 300, absint( $src['offset_x'] ) ) : 24,
			'anchor'         => $pick( 'anchor', array( 'center', 'bottom' ), 'center' ),
			'offset_y'       => isset( $src['offset_y'] ) ? min( 300, absint( $src['offset_y'] ) ) : 24,
			'width'          => isset( $src['width'] ) ? max( 56, min( 120, absint( $src['width'] ) ) ) : 78,
			'style'          => $pick( 'style', array( 'line', 'bare', 'solid', 'tint' ), 'line' ),
			'lang'           => $pick( 'lang', array( 'auto', 'zh', 'en' ), 'auto' ),
			'mobile'         => $pick( 'mobile', array( 'bubble', 'hide', 'show' ), 'bubble' ),
			'collapsible'    => ! empty( $src['collapsible'] ),
			'collapse_icon'  => $pick( 'collapse_icon', $collapse_keys, 'chevron' ),
			'collapse_image' => isset( $src['collapse_image'] ) ? esc_url_raw( trim( (string) $src['collapse_image'] ) ) : '',
			'collapse_svg'   => isset( $src['collapse_svg'] ) ? HCR_Rail::clean_svg( (string) $src['collapse_svg'] ) : '',
			'collapse_style' => $pick( 'collapse_style', array( 'light', 'brand' ), 'light' ),
			'collapse_shape' => $pick( 'collapse_shape', array( 'circle', 'rounded' ), 'circle' ),
			'collapse_color' => $collapse_color,
			'items'          => array(),
		);

		$icons = HCR_Rail::icons_list();
		$raw   = isset( $src['items'] ) && is_array( $src['items'] ) ? $src['items'] : array();

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$type  = isset( $row['type'] ) && in_array( $row['type'], array( 'chat', 'link', 'qr' ), true ) ? $row['type'] : 'link';
			$icon  = isset( $row['icon'] ) && isset( $icons[ $row['icon'] ] ) ? $row['icon'] : 'link';
			$color = isset( $row['color'] ) ? sanitize_hex_color( $row['color'] ) : '';
			if ( ! $color ) {
				$color = '#2C2C2A';
			}

			$config['items'][] = array(
				'on'         => ! empty( $row['on'] ),
				'type'       => $type,
				'icon'       => $icon,
				'label'      => array(
					'zh' => isset( $row['label_zh'] ) ? sanitize_text_field( (string) $row['label_zh'] ) : '',
					'en' => isset( $row['label_en'] ) ? sanitize_text_field( (string) $row['label_en'] ) : '',
				),
				'url'        => isset( $row['url'] ) ? esc_url_raw( trim( (string) $row['url'] ) ) : '',
				'new_tab'    => ! empty( $row['new_tab'] ),
				'qr'         => isset( $row['qr'] ) ? esc_url_raw( trim( (string) $row['qr'] ) ) : '',
				'color'      => $color,
				'sep_before' => ! empty( $row['sep_before'] ),
			);
		}

		if ( empty( $config['items'] ) ) {
			$defaults        = HCR_Rail::defaults();
			$config['items'] = $defaults['items'];
		}

		return $config;
	}

	public static function handle() {
		if ( empty( $_POST['hcr_action'] ) ) {
			return;
		}
		if ( ! isset( $_GET['page'] ) || self::SLUG !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( 'hcr_save' );

		$raw    = sanitize_text_field( wp_unslash( $_POST['hcr_action'] ) );
		$parts  = explode( ':', $raw );
		$action = $parts[0];
		$dir    = isset( $parts[1] ) ? $parts[1] : '';
		$index  = isset( $parts[2] ) ? absint( $parts[2] ) : -1;

		if ( 'reset' === $action ) {
			delete_option( HCR_Rail::OPTION );
			self::redirect( array( 'updated' => '1' ) );
		}

		if ( 'import' === $action ) {
			self::import();
		}

		$config = self::read_input( wp_unslash( $_POST ) );
		$items  = $config['items'];

		if ( 'add' === $action ) {
			$items[] = array(
				'on'         => true,
				'type'       => 'link',
				'icon'       => 'link',
				'label'      => array( 'zh' => '新条目', 'en' => 'New item' ),
				'url'        => '',
				'new_tab'    => true,
				'qr'         => '',
				'color'      => '#2C2C2A',
				'sep_before' => false,
			);
		}

		if ( 'remove' === $action && isset( $items[ $index ] ) ) {
			unset( $items[ $index ] );
			$items = array_values( $items );
		}

		if ( 'move' === $action && isset( $items[ $index ] ) ) {
			$swap = ( 'up' === $dir ) ? $index - 1 : $index + 1;
			if ( isset( $items[ $swap ] ) ) {
				$tmp             = $items[ $index ];
				$items[ $index ] = $items[ $swap ];
				$items[ $swap ]  = $tmp;
				$items           = array_values( $items );
			}
		}

		$config['items'] = $items;
		update_option( HCR_Rail::OPTION, $config );

		self::redirect( array( 'updated' => '1' ) );
	}

	private static function import() {
		if ( empty( $_FILES['hcr_import_file'] ) || ! is_array( $_FILES['hcr_import_file'] ) ) {
			self::redirect( array( 'hcr_err' => 'no_file' ) );
		}

		$file = $_FILES['hcr_import_file'];

		if ( ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::redirect( array( 'hcr_err' => 'upload' ) );
		}

		if ( $file['size'] > 262144 ) {
			self::redirect( array( 'hcr_err' => 'size' ) );
		}

		$data = json_decode( file_get_contents( $file['tmp_name'] ), true );

		if ( ! is_array( $data ) || empty( $data['items'] ) || ! is_array( $data['items'] ) ) {
			self::redirect( array( 'hcr_err' => 'format' ) );
		}

		$post_like         = $data;
		$post_like['items'] = array();

		foreach ( $data['items'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$post_like['items'][] = array(
				'on'         => ! empty( $item['on'] ),
				'type'       => isset( $item['type'] ) ? $item['type'] : 'link',
				'icon'       => isset( $item['icon'] ) ? $item['icon'] : 'link',
				'label_zh'   => isset( $item['label']['zh'] ) ? $item['label']['zh'] : '',
				'label_en'   => isset( $item['label']['en'] ) ? $item['label']['en'] : '',
				'url'        => isset( $item['url'] ) ? $item['url'] : '',
				'new_tab'    => ! empty( $item['new_tab'] ),
				'qr'         => isset( $item['qr'] ) ? $item['qr'] : '',
				'color'      => isset( $item['color'] ) ? $item['color'] : '#2C2C2A',
				'sep_before' => ! empty( $item['sep_before'] ),
			);
		}

		update_option( HCR_Rail::OPTION, self::read_input( $post_like ) );
		self::redirect( array( 'imported' => '1' ) );
	}

	public static function export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}

		check_admin_referer( 'hcr_export' );

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="hc-side-rail-' . gmdate( 'Ymd-His' ) . '.json"' );

		echo wp_json_encode(
			HCR_Rail::config(),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		exit;
	}

	private static function field( $label, $control, $class = '' ) {
		printf(
			'<label class="%1$s"><span>%2$s</span>%3$s</label>',
			esc_attr( $class ),
			esc_html( $label ),
			$control // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_* below.
		);
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$config = HCR_Rail::config();
		$icons  = HCR_Rail::icons_list();
		$types  = array(
			'chat' => '在线沟通（打开客服）',
			'link' => '链接',
			'qr'   => '二维码',
		);

		$presets      = HCR_Rail::collapse_icons();
		$preview_html = '';
		if ( 'image' === $config['collapse_icon'] && ! empty( $config['collapse_image'] ) ) {
			$preview_html = '<img src="' . esc_url( $config['collapse_image'] ) . '" alt="">';
		} elseif ( 'svg' === $config['collapse_icon'] && ! empty( $config['collapse_svg'] ) ) {
			$preview_html = HCR_Rail::clean_svg( $config['collapse_svg'] );
		} elseif ( isset( $presets[ $config['collapse_icon'] ] ) ) {
			$preview_html = $presets[ $config['collapse_icon'] ]['svg'];
		}
		?>
		<div class="wrap hcr-wrap">
			<h1>
				Side Rail
				<a class="page-title-action" href="<?php echo esc_url( HCR_URL . 'preview.html' ); ?>" target="_blank" rel="noopener">样式预览</a>
			</h1>

			<?php if ( ! empty( $_GET['updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p>设置已保存。</p></div>
			<?php endif; ?>

			<?php if ( ! empty( $_GET['imported'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p>设置已导入并覆盖当前配置。</p></div>
			<?php endif; ?>

			<?php if ( ! empty( $_GET['hcr_err'] ) ) : ?>
				<?php
				$messages = array(
					'no_file' => '没有选择文件。',
					'upload'  => '文件上传失败，请重试。',
					'size'    => '文件太大（上限 256 KB）。',
					'format'  => '这不是本插件导出的 JSON，或者文件已损坏。',
				);
				$err_key  = sanitize_key( wp_unslash( $_GET['hcr_err'] ) );
				$message  = isset( $messages[ $err_key ] ) ? $messages[ $err_key ] : '导入失败。';
				?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $message ); ?></p></div>
			<?php endif; ?>

			<p class="description hcr-lead">
				这里改的就是前台那条竖栏。“在线沟通”会调用客服插件的 <code>Chatdesk.open()</code>，取不到时退化为 <code>#chatdesk</code> 跳转。
				记得在客服插件里勾上“隐藏自带的聊天图标”，否则两个按钮会挤在同一个角落。
			</p>

			<form method="post">
				<?php wp_nonce_field( 'hcr_save' ); ?>

				<h2>轨道</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">位置</th>
						<td>
							<select name="position">
								<option value="right" <?php selected( $config['position'], 'right' ); ?>>右侧</option>
								<option value="left" <?php selected( $config['position'], 'left' ); ?>>左侧</option>
							</select>
							&nbsp;&nbsp;
							<select name="anchor">
								<option value="center" <?php selected( $config['anchor'], 'center' ); ?>>垂直居中</option>
								<option value="bottom" <?php selected( $config['anchor'], 'bottom' ); ?>>靠底部</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">距边缘</th>
						<td>
							左右 <input type="number" name="offset_x" min="0" max="300" step="1" value="<?php echo esc_attr( $config['offset_x'] ); ?>" class="small-text"> px
							&nbsp;&nbsp;上下 <input type="number" name="offset_y" min="0" max="300" step="1" value="<?php echo esc_attr( $config['offset_y'] ); ?>" class="small-text"> px
							<span class="description">上下只在“靠底部”时生效。</span>
						</td>
					</tr>
					<tr>
						<th scope="row">宽度</th>
						<td>
							<input type="number" name="width" min="56" max="120" step="1" value="<?php echo esc_attr( $config['width'] ); ?>" class="small-text"> px
						</td>
					</tr>
					<tr>
						<th scope="row">图标风格</th>
						<td>
							<select name="style">
								<option value="line" <?php selected( $config['style'], 'line' ); ?>>白底线稿（推荐）</option>
								<option value="bare" <?php selected( $config['style'], 'bare' ); ?>>纯线稿（无底圆，图标更大）</option>
								<option value="solid" <?php selected( $config['style'], 'solid' ); ?>>彩色圆底</option>
								<option value="tint" <?php selected( $config['style'], 'tint' ); ?>>品牌浅底</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">文字语言</th>
						<td>
							<select name="lang">
								<option value="auto" <?php selected( $config['lang'], 'auto' ); ?>>跟随站点语言</option>
								<option value="en" <?php selected( $config['lang'], 'en' ); ?>>始终英文</option>
								<option value="zh" <?php selected( $config['lang'], 'zh' ); ?>>始终中文</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">手机上</th>
						<td>
							<select name="mobile">
								<option value="bubble" <?php selected( $config['mobile'], 'bubble' ); ?>>收成圆钮（推荐）</option>
								<option value="show" <?php selected( $config['mobile'], 'show' ); ?>>照常显示</option>
								<option value="hide" <?php selected( $config['mobile'], 'hide' ); ?>>隐藏</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">收起按钮</th>
						<td>
							<label><input type="checkbox" name="collapsible" value="1" <?php checked( ! empty( $config['collapsible'] ) ); ?>> 显示底部“收起”</label>
						</td>
					</tr>
					<tr>
						<th scope="row">收起后显示</th>
						<td>
							<div class="hcr-icon-picker">
								<?php foreach ( $presets as $key => $preset ) : ?>
									<label class="hcr-icon-opt">
										<input type="radio" name="collapse_icon" value="<?php echo esc_attr( $key ); ?>" <?php checked( $config['collapse_icon'], $key ); ?>>
										<span class="hcr-icon-face">
											<?php
											if ( '' !== $preset['svg'] ) {
												echo $preset['svg']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plugin markup.
											} else {
												echo '<em>' . esc_html( 'image' === $key ? '图片' : 'SVG' ) . '</em>';
											}
											?>
										</span>
										<span class="hcr-icon-name"><?php echo esc_html( $preset['label'] ); ?></span>
									</label>
								<?php endforeach; ?>
							</div>

							<p class="hcr-fab-row">
								<span class="hcr-fab-label">实际效果</span>
								<span class="hcr-fab-preview<?php echo 'brand' === $config['collapse_style'] ? ' is-brand' : ''; ?><?php echo 'rounded' === $config['collapse_shape'] ? ' is-rounded' : ''; ?>" style="--c:<?php echo esc_attr( $config['collapse_color'] ); ?>"><?php echo $preview_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- preset markup or clean_svg(). ?></span>
							</p>

							<div class="hcr-when" data-when="image">
								<input type="text" name="collapse_image" value="<?php echo esc_attr( $config['collapse_image'] ); ?>" class="regular-text" placeholder="图片地址，也可以点右边从媒体库选">
								<button type="button" class="button" id="hcr-pick-image">从媒体库选择</button>
								<p class="description">PNG、JPG 或 .svg 文件都行。</p>
							</div>

							<div class="hcr-when" data-when="svg">
								<textarea name="collapse_svg" rows="4" class="large-text code" placeholder="&lt;svg viewBox=&quot;0 0 24 24&quot;&gt;…&lt;/svg&gt;"><?php echo esc_textarea( $config['collapse_svg'] ); ?></textarea>
								<p class="description">粘贴 SVG 源码。脚本、on* 事件和 javascript: 链接会在保存时被剥掉。</p>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row">收起后外观</th>
						<td>
							<select name="collapse_style">
								<option value="light" <?php selected( $config['collapse_style'], 'light' ); ?>>白底灰图标</option>
								<option value="brand" <?php selected( $config['collapse_style'], 'brand' ); ?>>品牌色圆钮（白色图标）</option>
							</select>
							&nbsp;&nbsp;
							<select name="collapse_shape">
								<option value="circle" <?php selected( $config['collapse_shape'], 'circle' ); ?>>圆形</option>
								<option value="rounded" <?php selected( $config['collapse_shape'], 'rounded' ); ?>>圆角方块</option>
							</select>
							&nbsp;&nbsp;
							<input type="color" name="collapse_color" value="<?php echo esc_attr( $config['collapse_color'] ); ?>">
							<p class="description">品牌色底的圆钮和常见客服悬浮球一个样子；圆角方块更接近系统应用图标。</p>
						</td>
					</tr>
				</table>

				<h2>条目</h2>
				<div class="hcr-items">
					<?php foreach ( $config['items'] as $i => $item ) : ?>
						<?php
						$label_zh  = isset( $item['label']['zh'] ) ? $item['label']['zh'] : '';
						$label_en  = isset( $item['label']['en'] ) ? $item['label']['en'] : '';
						$url       = isset( $item['url'] ) ? $item['url'] : '';
						$qr        = isset( $item['qr'] ) ? $item['qr'] : '';
						$color     = isset( $item['color'] ) ? $item['color'] : '#2C2C2A';
						$item_type = isset( $item['type'] ) ? $item['type'] : 'link';
						$item_icon = isset( $item['icon'] ) ? $item['icon'] : 'link';
						?>
						<div class="hcr-card">
							<div class="hcr-card-head">
								<span class="hcr-num"><?php echo esc_html( $i + 1 ); ?></span>
								<label class="hcr-inline">
									<input type="checkbox" name="items[<?php echo esc_attr( $i ); ?>][on]" value="1" <?php checked( ! empty( $item['on'] ) ); ?>>
									显示
								</label>
								<span class="hcr-spacer"></span>
								<button type="submit" name="hcr_action" value="move:up:<?php echo esc_attr( $i ); ?>" class="button button-small" <?php disabled( 0 === $i ); ?>>上移</button>
								<button type="submit" name="hcr_action" value="move:down:<?php echo esc_attr( $i ); ?>" class="button button-small" <?php disabled( count( $config['items'] ) - 1 === $i ); ?>>下移</button>
								<button type="submit" name="hcr_action" value="remove:<?php echo esc_attr( $i ); ?>" class="button button-small hcr-del" onclick="return confirm('删除这一项？');">删除</button>
							</div>

							<div class="hcr-grid">
								<?php
								$type_control = '<select name="items[' . esc_attr( $i ) . '][type]">';
								foreach ( $types as $value => $text ) {
									$type_control .= '<option value="' . esc_attr( $value ) . '"' . selected( $item_type, $value, false ) . '>' . esc_html( $text ) . '</option>';
								}
								$type_control .= '</select>';
								self::field( '类型', $type_control );

								$icon_control = '<select name="items[' . esc_attr( $i ) . '][icon]">';
								foreach ( $icons as $value => $text ) {
									$icon_control .= '<option value="' . esc_attr( $value ) . '"' . selected( $item_icon, $value, false ) . '>' . esc_html( $text ) . '</option>';
								}
								$icon_control .= '</select>';
								self::field( '图标', $icon_control );

								self::field(
									'颜色',
									'<input type="color" name="items[' . esc_attr( $i ) . '][color]" value="' . esc_attr( $color ) . '">'
								);

								self::field(
									'分隔线',
									'<span class="hcr-inline"><input type="checkbox" name="items[' . esc_attr( $i ) . '][sep_before]" value="1" ' . checked( ! empty( $item['sep_before'] ), true, false ) . '> 在本项上方画一条分隔线</span>',
									'hcr-check'
								);

								self::field(
									'中文文字',
									'<input type="text" name="items[' . esc_attr( $i ) . '][label_zh]" value="' . esc_attr( $label_zh ) . '" placeholder="在线沟通">'
								);

								self::field(
									'English text',
									'<input type="text" name="items[' . esc_attr( $i ) . '][label_en]" value="' . esc_attr( $label_en ) . '" placeholder="Live chat">'
								);

								self::field(
									'链接 / 地址',
									'<input type="text" name="items[' . esc_attr( $i ) . '][url]" value="' . esc_attr( $url ) . '" placeholder="https://wa.me/8613... 或 /quote/ 或 mailto:...">',
									'hcr-wide'
								);

								self::field(
									'新窗口',
									'<span class="hcr-inline"><input type="checkbox" name="items[' . esc_attr( $i ) . '][new_tab]" value="1" ' . checked( ! empty( $item['new_tab'] ), true, false ) . '> 在新标签页打开</span>',
									'hcr-check'
								);

								self::field(
									'二维码图片地址（类型为“二维码”时使用）',
									'<input type="text" name="items[' . esc_attr( $i ) . '][qr]" value="' . esc_attr( $qr ) . '" placeholder="https://www.hecrafts.com/wp-content/uploads/wechat.png">',
									'hcr-wide'
								);
								?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>

				<p>
					<button type="submit" name="hcr_action" value="add" class="button">+ 添加条目</button>
				</p>

				<p class="submit">
					<button type="submit" name="hcr_action" value="save" class="button button-primary">保存更改</button>
					<button type="submit" name="hcr_action" value="reset" class="button" onclick="return confirm('恢复默认设置？当前配置会被清掉。');">恢复默认</button>
				</p>
			</form>

			<hr>

			<h2>备份与迁移</h2>
			<p>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=hcr_export' ), 'hcr_export' ) ); ?>">导出设置（.json）</a>
			</p>
			<form method="post" enctype="multipart/form-data">
				<?php wp_nonce_field( 'hcr_save' ); ?>
				<input type="file" name="hcr_import_file" accept=".json,application/json">
				<button type="submit" name="hcr_action" value="import" class="button">导入设置</button>
				<span class="description">导入会覆盖当前全部设置，导出文件留一份更保险。</span>
			</form>
		</div>

		<script>
		(function () {
			var radios = Array.prototype.slice.call(document.querySelectorAll('input[name="collapse_icon"]'));
			var whens = Array.prototype.slice.call(document.querySelectorAll('.hcr-when'));

			function sync() {
				var on = document.querySelector('input[name="collapse_icon"]:checked');
				var value = on ? on.value : 'chevron';
				whens.forEach(function (el) {
					el.style.display = el.getAttribute('data-when') === value ? '' : 'none';
				});
			}

			radios.forEach(function (r) { r.addEventListener('change', sync); });
			sync();

			var btn = document.getElementById('hcr-pick-image');
			var input = document.querySelector('input[name="collapse_image"]');
			var preview = document.querySelector('.hcr-fab-preview');
			var frame = null;

			if (btn && input && window.wp && window.wp.media) {
				btn.addEventListener('click', function (e) {
					e.preventDefault();
					if (!frame) {
						frame = wp.media({
							title: '选择收起钮图片',
							library: { type: 'image' },
							button: { text: '使用这张图片' },
							multiple: false
						});
						frame.on('select', function () {
							var att = frame.state().get('selection').first().toJSON();
							input.value = att.url;
							if (preview) {
								preview.innerHTML = '<img src="' + att.url + '" alt="">';
							}
						});
					}
					frame.open();
				});
			}
		})();
		</script>

		<style>
			.hcr-wrap{max-width:1080px}
			.hcr-lead{max-width:760px;margin:8px 0 18px;line-height:1.7}
			.hcr-row-help{margin:6px 0 0}
			.hcr-fab-preview{display:inline-flex;align-items:center;justify-content:center;width:48px;height:48px;margin-left:12px;border-radius:50%;background:#fff;border:1px solid #dcdcde;color:#5f5e5a;box-shadow:0 2px 8px rgba(16,24,40,.08);vertical-align:middle}
			.hcr-fab-preview.is-brand{background:var(--c,#1972f5);color:#fff;border-color:transparent}
			.hcr-fab-preview.is-rounded{border-radius:14px}
			.hcr-fab-preview svg{width:22px;height:22px;display:block}
			.hcr-fab-preview img{width:26px;height:26px;object-fit:contain;border-radius:50%}
			.hcr-icon-picker{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px;max-width:780px}
			.hcr-icon-opt{position:relative;display:flex;flex-direction:column;align-items:center;gap:5px;width:78px;padding:9px 4px 7px;background:#fff;border:1px solid #dcdcde;border-radius:10px;cursor:pointer;transition:border-color .15s,box-shadow .15s,background .15s}
			.hcr-icon-opt:hover{border-color:#8c8f94}
			.hcr-icon-opt input{position:absolute;opacity:0;pointer-events:none}
			.hcr-icon-opt:has(input:checked){border-color:#2271b1;background:#f6f9fc;box-shadow:0 0 0 1px #2271b1}
			.hcr-icon-face{display:flex;align-items:center;justify-content:center;width:36px;height:36px;color:#3c434a}
			.hcr-icon-face svg{display:block;width:22px;height:22px}
			.hcr-icon-face em{font-style:normal;font-size:11px;color:#646970}
			.hcr-icon-name{font-size:11px;line-height:1.3;color:#50575e;text-align:center}
			.hcr-fab-row{display:flex;align-items:center;gap:10px;margin:0 0 14px}
			.hcr-fab-label{font-size:12px;color:#646970}
			.hcr-when{margin-top:8px}
			.hcr-when .description{margin:6px 0 0}
			.hcr-items{display:flex;flex-direction:column;gap:12px;margin:6px 0 18px}
			.hcr-card{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:12px 14px}
			.hcr-card-head{display:flex;align-items:center;gap:10px;padding-bottom:10px;border-bottom:1px solid #f0f0f1;margin-bottom:12px}
			.hcr-num{display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:50%;background:#f0f0f1;font-size:12px;color:#50575e}
			.hcr-spacer{flex:1}
			.hcr-inline{display:inline-flex;align-items:center;gap:6px;font-size:13px;color:#50575e}
			.hcr-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px 14px}
			.hcr-grid>label{display:flex;flex-direction:column;gap:4px;font-size:12.5px;color:#50575e}
			.hcr-grid>label>span:first-child{font-weight:500;color:#3c434a}
			.hcr-grid input[type=text],.hcr-grid select{width:100%;max-width:none}
			.hcr-grid input[type=color]{width:100%;height:30px;padding:2px;border-radius:4px}
			.hcr-grid .hcr-wide{grid-column:span 2}
			.hcr-grid .hcr-check{justify-content:flex-end;padding-bottom:4px}
			.hcr-del{color:#b32d2e!important;border-color:#e6b8b8!important}
			@media(max-width:900px){.hcr-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
		</style>
		<?php
	}
}
