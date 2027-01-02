/* Generado desde pcs/rules.json por CHECK.html (o por la exportación). No se edita a mano. */
window.PCS_RULES = {
	"formatVersion": 4,
	"namePattern": "^[a-z0-9]+(-[a-z0-9]+)*$",
	"pagePattern": "^[a-z0-9]+(-[a-z0-9]+)*(/[a-z0-9]+(-[a-z0-9]+)*){0,3}$",
	"fieldPattern": "^[a-zA-Z][a-zA-Z0-9_]*$",
	"fragmentPattern": "^[A-Za-z][-A-Za-z0-9_:.]*$",
	"classListPattern": "^-?[_a-zA-Z][-_a-zA-Z0-9]*( +-?[_a-zA-Z][-_a-zA-Z0-9]*)*$",
	"sizesPattern": "^[-a-zA-Z0-9 (),.:%+*/]+$",
	"servedPattern": "^[a-z0-9]+(-[a-z0-9]+)*(/[a-z0-9]+(-[a-z0-9]+)*)*/$",
	"globalAttributes": ["class", "id", "style", "title", "role", "aria-*", "data-*"],
	"knownHosts": {
		"fonts": ["fonts.googleapis.com", "fonts.gstatic.com", "use.typekit.net"],
		"video": ["www.youtube.com", "www.youtube-nocookie.com", "player.vimeo.com"],
		"maps": ["maps.googleapis.com", "www.google.com", "api.mapbox.com"]
	},
	"forbiddenFilesPattern": "\\.(php\\d*|phtml|phtm|phar|pht|phps|cgi|fcgi|pl|py|sh|bat|ps1|asp|aspx|jsp|shtml?)(\\.|$)|(^|/)(\\.htaccess|\\.user\\.ini|web\\.config)$",
	"unservedFilesPattern": "\\.(var|asis)(\\.|$)|\\.map\\.|^(?![\\s\\S]*\\.(css|js)\\.map$)[\\s\\S]*\\.map$|\\.(php_|php~|php-dist|inc)$|(^|/)php\\.ini$",
	"pageMaxBytes": 2097152,
	"imageWarningBytes": 307200,
	"lists": {
		"attributes": {
			"data-pcs-list": {
				"required": true,
				"pattern": "name"
			},
			"data-pcs-count": {
				"required": false,
				"integer": {
					"min": 1,
					"max": 50
				}
			},
			"data-pcs-skip": {
				"required": false,
				"integer": {
					"min": 0,
					"max": 50
				}
			},
			"data-pcs-exclude-current": {
				"required": false,
				"values": [""]
			},
			"data-pcs-url": {
				"required": false,
				"values": [""]
			}
		},
		"item": "data-pcs-item",
		"empty": "data-pcs-empty",
		"initial": "data-pcs-initial",
		"more": "data-pcs-more",
		"loading": "data-pcs-loading",
		"error": "data-pcs-error",
		"search": "data-pcs-search",
		"searchInput": "q",
		"filter": "data-pcs-filter",
		"options": "data-pcs-options",
		"url": "data-pcs-url",
		"maxLimit": 50
	},
	"attributeMarks": {
		"notOn": ["html", "head", "body", "title", "script", "style", "textarea", "template", "noscript", "xmp", "iframe", "noembed", "noframes", "plaintext", "area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "param", "source", "track", "wbr"],
		"replaces": {
			"a": ["href"],
			"img": ["src", "srcset"],
			"form": ["action", "method"]
		},
		"engine": ["data-pcs-next", "data-pcs-final", "data-pcs-source", "data-pcs-params", "data-pcs-texts", "data-pcs-status", "data-pcs-done", "data-pcs-default", "data-pcs-hidden", "data-pcs-item", "data-pcs-mark", "data-pcs-action", "data-pcs-preview"]
	},
	"marks": {
		"pcs-part": {
			"attributes": {
				"name": {
					"required": true,
					"pattern": "name"
				}
			},
			"content": "empty"
		},
		"pcs-link": {
			"attributes": {
				"page": {
					"required": true,
					"pattern": "page"
				},
				"anchor": {
					"required": false,
					"pattern": "fragment"
				},
				"current-class": {
					"required": false,
					"pattern": "classList"
				}
			},
			"attribute": {
				"on": ["a"],
				"value": "page"
			},
			"content": "inline"
		},
		"pcs-meta": {
			"attributes": {
				"structured-data": {
					"required": false,
					"values": ["off"]
				}
			},
			"content": "empty"
		},
		"pcs-image": {
			"attributes": {
				"brand": {
					"required": true,
					"pattern": "name",
					"values": ["logo", "partners", "partners-vertical", "loader-animation", "loader-logo", "loader-screen", "loader-screen-mobile"]
				},
				"alt": {
					"required": false
				},
				"class": {
					"required": false
				},
				"width": {
					"required": false,
					"integer": {
						"min": 1,
						"max": 10000
					}
				},
				"height": {
					"required": false,
					"integer": {
						"min": 1,
						"max": 10000
					}
				},
				"loading": {
					"required": false,
					"values": ["lazy", "eager"]
				},
				"decoding": {
					"required": false,
					"values": ["async", "sync", "auto"]
				},
				"sizes": {
					"required": false,
					"pattern": "sizes"
				}
			},
			"attribute": {
				"on": ["img"],
				"value": "brand"
			},
			"passesGlobalAttributes": false,
			"content": "empty"
		},
		"pcs-text": {
			"attributes": {
				"key": {
					"required": true
				}
			},
			"attribute": {
				"on": "*",
				"value": "key",
				"keep": true
			},
			"content": "text"
		},
		"pcs-list": {
			"attributes": {
				"resource": {
					"required": true,
					"pattern": "name"
				},
				"count": {
					"required": false,
					"integer": {
						"min": 1,
						"max": 100
					},
					"default": 10
				}
			},
			"content": "template"
		},
		"pcs-form": {
			"attributes": {
				"action": {
					"required": true,
					"pattern": "name"
				}
			},
			"attribute": {
				"on": ["form"],
				"value": "action"
			},
			"content": "any"
		}
	}
}
