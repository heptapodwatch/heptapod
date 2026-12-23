use std::sync::OnceLock;

use regex::Regex;
use scraper::{ElementRef, Html, Node};

/// Empty and error pages are short; a longer body is never judged, so a large page is not parsed on every run.
pub const MAX_INSPECTED_BYTES: usize = 65_536;
/// The visible text of an error message shown as the page, a stack trace included.
const MAX_ERROR_TEXT_BYTES: usize = 8_192;

/// A known page that a server or application shows instead of the site.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum ErrorPage {
    ServerDefault,
    DirectoryListing,
    Database,
    Php,
    Application,
    Suspended,
}

impl ErrorPage {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::ServerDefault => "server_default",
            Self::DirectoryListing => "directory_listing",
            Self::Database => "database",
            Self::Php => "php",
            Self::Application => "application",
            Self::Suspended => "suspended",
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum PageContent {
    /// Nothing in the document could render.
    Blank,
    Error(ErrorPage),
    Other,
}

struct Fingerprints {
    default_title: Option<Regex>,
    php: Option<Regex>,
    database: Option<Regex>,
    application: Option<Regex>,
}

/// Every pattern is anchored at both ends: it matches the whole title or the whole visible text, never a quote in a page.
fn fingerprints() -> &'static Fingerprints {
    static FINGERPRINTS: OnceLock<Fingerprints> = OnceLock::new();
    FINGERPRINTS.get_or_init(|| Fingerprints {
        default_title: Regex::new(
            r"^(?:welcome to (?:nginx|openresty)!|test page for the (?:nginx |apache )?http server on .{1,60}|http server test page powered by:? .{1,60}|apache2 (?:\w+ )?default page: it works|iis windows(?: server)?|caddy works!|web server's default page|domain default page)$",
        )
        .ok(),
        // WordPress shows its messages in the site language: EN and DE. PHP prints its warnings first and WordPress its own notice after the fatal error.
        php: Regex::new(
            r"^(?:(?:php )?(?:warning|notice|deprecated): .+? on line \d+ )*(?:php )?(?:fatal|parse) error: .+ on line \d+(?: (?:there has been a critical error on this website|auf dieser website ist ein kritischer fehler aufgetreten|es gab einen kritischen fehler auf (?:deiner|ihrer|dieser) website)\..*)?$",
        )
        .ok(),
        database: Regex::new(
            r"^(?:error establishing a database connection|fehler beim aufbau einer datenbankverbindung)\.?(?: this either means that the username and password .+)?$",
        )
        .ok(),
        application: Regex::new(
            r"^(?:(?:there has been a critical error on this website|auf dieser website ist ein kritischer fehler aufgetreten|es gab einen kritischen fehler auf (?:deiner|ihrer|dieser) website)\.(?: please check your site admin email inbox for instructions\.| bitte überprüfen? .{1,160} anweisungen\.)?(?: learn more about troubleshooting wordpress\.?| (?:erfahren? (?:sie )?)?mehr über die problembehandlung in wordpress(?: erfahren)?\.?)?|the website encountered an unexpected error\.(?: please)? try again later\.?)$",
        )
        .ok(),
    })
}

/// Elements that render nothing by themselves. Any other element counts as content, so an unknown one never makes a page blank.
const INERT_ELEMENTS: &[&str] = &[
    "html", "head", "title", "meta", "base", "link", "body", "div", "span", "p", "br", "main",
    "header", "footer", "section", "article", "nav", "aside",
];

pub fn inspect(body: &[u8]) -> PageContent {
    if body.len() > MAX_INSPECTED_BYTES {
        return PageContent::Other;
    }
    let document = Html::parse_document(&String::from_utf8_lossy(body));
    let mut title = String::new();
    let mut text = String::new();
    let mut renders = false;
    let mut heading = false;
    for node in document.tree.nodes() {
        match node.value() {
            Node::Text(value) => {
                match node
                    .parent()
                    .and_then(ElementRef::wrap)
                    .map(|p| p.value().name())
                {
                    Some("title") => title.push_str(value),
                    Some("script" | "style" | "noscript" | "template") => {}
                    _ => {
                        text.push(' ');
                        text.push_str(value);
                    }
                }
            }
            Node::Element(element) => {
                heading = heading || element.name() == "h1";
                renders = renders
                    || !INERT_ELEMENTS.contains(&element.name())
                    || element.attr("style").is_some()
                    || element.attr("background").is_some()
                    || element
                        .attr("http-equiv")
                        .is_some_and(|value| value.eq_ignore_ascii_case("refresh"))
                    || element.attr("rel").is_some_and(|value| {
                        let value = value.to_ascii_lowercase();
                        value.contains("stylesheet") || value.contains("preload")
                    });
            }
            _ => {}
        }
    }
    let title = normalized(&title);
    let text = normalized(&text);
    if text.is_empty() && !renders {
        return PageContent::Blank;
    }
    error_page(&title, &text, heading).map_or(PageContent::Other, PageContent::Error)
}

fn error_page(title: &str, text: &str, heading: bool) -> Option<ErrorPage> {
    let known = fingerprints();
    let matches = |pattern: &Option<Regex>, value: &str| {
        pattern.as_ref().is_some_and(|re| re.is_match(value))
    };

    if matches(&known.default_title, title)
        || (text == "it works!"
            && (title == "it works! apache httpd" || (title.is_empty() && heading)))
    {
        return Some(ErrorPage::ServerDefault);
    }
    // Only the web root: a listing in a subfolder can be the page someone wants to publish.
    if (title == "index of /" && text.starts_with("index of /"))
        || (title == "directory listing for /" && text.starts_with("directory listing for /"))
    {
        return Some(ErrorPage::DirectoryListing);
    }
    if text.len() > MAX_ERROR_TEXT_BYTES {
        return None;
    }
    if title == "account suspended" && text.contains("contact your hosting provider") {
        return Some(ErrorPage::Suspended);
    }
    if matches(&known.database, text) {
        return Some(ErrorPage::Database);
    }
    if matches(&known.php, text) {
        return Some(ErrorPage::Php);
    }
    matches(&known.application, text).then_some(ErrorPage::Application)
}

/// Lower case with single spaces and straight apostrophes; markup such as `<b>Fatal error</b>:` leaves no space before the colon.
fn normalized(value: &str) -> String {
    value
        .replace(['\u{feff}', '\u{200b}'], "")
        .replace('\u{2019}', "'")
        .split_whitespace()
        .collect::<Vec<_>>()
        .join(" ")
        .replace(" :", ":")
        .to_lowercase()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_a_page_that_cannot_render_is_blank() {
        for body in [
            "",
            " \r\n\t",
            "\u{feff}",
            "<html><head></head><body></body></html>",
            "<!DOCTYPE html><html><head><meta charset=\"utf-8\"><title>Shop</title><link rel=\"icon\" href=\"/i.png\"></head><body><!-- cached --><div id=\"app\">&nbsp;</div></body></html>",
        ] {
            assert_eq!(inspect(body.as_bytes()), PageContent::Blank, "{body}");
        }
        for body in [
            "ok",
            "<h1>Hi there.</h1>",
            "<body><div id=\"root\"></div><script src=\"/app.js\"></script></body>",
            "<head><link rel=\"stylesheet\" href=\"/a.css\"></head><body></body>",
            "<body><img src=\"/soon.png\" alt=\"\"></body>",
            "<body><iframe src=\"/embed\"></iframe></body>",
            "<body><form action=\"/login\"></form></body>",
            "<body><div style=\"background:url(/hero.jpg)\"></div></body>",
            "<head><meta http-equiv=\"Refresh\" content=\"0;url=/en\"></head>",
            "<body><my-app></my-app></body>",
        ] {
            assert_eq!(inspect(body.as_bytes()), PageContent::Other, "{body}");
        }
        // Too long to be judged, even though nothing in it renders.
        assert_eq!(
            inspect(" ".repeat(MAX_INSPECTED_BYTES + 1).as_bytes()),
            PageContent::Other
        );
    }

    #[test]
    fn recognizes_known_pages_shown_instead_of_the_site() {
        for (body, expected) in [
            (
                "<html><head><title>Welcome to nginx!</title><style>body{}</style></head><body><h1>Welcome to nginx!</h1><p>If you see this page, the nginx web server is successfully installed.</p></body></html>",
                ErrorPage::ServerDefault,
            ),
            (
                "<title>Test Page for the Nginx HTTP Server on Red Hat Enterprise Linux</title><h1>Welcome</h1>",
                ErrorPage::ServerDefault,
            ),
            (
                "<title>Apache2 Ubuntu Default Page: It works</title><p>It works!</p>",
                ErrorPage::ServerDefault,
            ),
            (
                "<html><body><h1>It works!</h1></body></html>\n",
                ErrorPage::ServerDefault,
            ),
            (
                "<title>Web Server&#8217;s Default Page</title><h1>Hello</h1>",
                ErrorPage::ServerDefault,
            ),
            (
                "<html><head><title>Index of /</title></head><body><h1>Index of /</h1><hr><pre><a href=\"../\">../</a>\n<a href=\"wp-content/\">wp-content/</a></pre></body></html>",
                ErrorPage::DirectoryListing,
            ),
            (
                "<title>Database Error</title><body><h1>Error establishing a database connection</h1></body>",
                ErrorPage::Database,
            ),
            (
                "<br />\n<b>Fatal error</b>:  Uncaught Error: Call to undefined function foo() in /var/www/index.php:3\nStack trace:\n#0 {main}\n  thrown in <b>/var/www/index.php</b> on line <b>3</b><br />",
                ErrorPage::Php,
            ),
            (
                "PHP Parse error:  syntax error, unexpected token in /srv/index.php on line 12",
                ErrorPage::Php,
            ),
            (
                "<b>Warning</b>: require(a.php): Failed to open stream in <b>/srv/index.php</b> on line <b>2</b><br /><b>Fatal error</b>: Uncaught Error in <b>/srv/index.php</b> on line <b>2</b><p>There has been a critical error on this website.</p>",
                ErrorPage::Php,
            ),
            (
                "<title>WordPress &rsaquo; Error</title><p>There has been a critical error on this website.</p><p><a href=\"#\">Learn more about troubleshooting WordPress.</a></p>",
                ErrorPage::Application,
            ),
            (
                "<title>Datenbankfehler</title><h1>Fehler beim Aufbau einer Datenbankverbindung</h1>",
                ErrorPage::Database,
            ),
            (
                "<title>WordPress &rsaquo; Fehler</title><p>Es gab einen kritischen Fehler auf deiner Website. Bitte überprüfe den Posteingang deiner Website-Administrator-E-Mail-Adresse für weitere Anweisungen.</p><p><a href=\"#\">Erfahre mehr über die Problembehandlung in WordPress.</a></p>",
                ErrorPage::Application,
            ),
            (
                "<p>Auf dieser Website ist ein kritischer Fehler aufgetreten.</p><p><a href=\"#\">Mehr über die Problembehandlung in WordPress erfahren.</a></p>",
                ErrorPage::Application,
            ),
            (
                "<title>Account Suspended</title><h1>Account Suspended</h1><p>This Account has been suspended.</p><p>Contact your hosting provider for more information.</p>",
                ErrorPage::Suspended,
            ),
        ] {
            assert_eq!(
                inspect(body.as_bytes()),
                PageContent::Error(expected),
                "{body}"
            );
        }
    }

    #[test]
    fn a_page_that_quotes_an_error_message_is_not_an_error_page() {
        for body in [
            "<title>Fix it</title><nav>Blog</nav><article><h1>Error establishing a database connection</h1><p>WordPress shows this when MySQL is down.</p></article>",
            "<title>How to</title><h1>Error establishing a database connection</h1><p>Five ways to repair it.</p>",
            "<title>PHP help</title><p>Fatal error: Uncaught Error in /var/www/index.php on line 3 means that a function is missing.</p>",
            "<title>Welcome to nginx! | Server notes</title><p>If you see this page, nginx works.</p>",
            "<title>Index of /downloads/</title><h1>Index of /downloads/</h1><pre>setup.zip</pre>",
            "<title>Our workshop</title><h1>It works!</h1>",
            "It works!",
            "<title>Account suspended</title><p>We explain why a shop closes an account.</p>",
        ] {
            assert_eq!(inspect(body.as_bytes()), PageContent::Other, "{body}");
        }
        let article = format!(
            "<title>Database Error</title><h1>Error establishing a database connection</h1><p>{}</p>",
            "The message appears when the server is busy. ".repeat(400)
        );
        assert_eq!(inspect(article.as_bytes()), PageContent::Other);
    }
}
