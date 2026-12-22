# API reference

Below is a list of the public methods in the common classes you will most likely use. For the full signatures and
the exceptions they throw, see the docblocks in `src/Jagua/`.

```php
$router->
    respond($method = null, $path = '*', $callback = null, $name = null)  // Add a route; returns nothing
                                                    // $method: an HttpMethod case, an uppercase name, or a list of them
                                                    // $callback: a callable, or a lazy callback: [SomeClass::class,
                                                    // 'method']
                                                    // $name: the route name, for getPathFor()
    setLazyCallbackFactory($factory)                // Build and call the lazy callbacks: $factory($class, $method,
                                                    // $args); null for the default
    get($path = '*', $callback = null, $name = null) // Same as respond('GET', ...); also post, put, delete, head,
                                                     // options, patch
    middleware($callback, $method = null)           // Add a callback that runs before the route, on every request it
                                                    // matches (respond($method, '*', $callback))
    with($namespace, $routes)                       // Add the routes of a callable or of a file under a namespace
    match($uri, $method)                            // Return the MatchResult of a request: middleware, routes, params;
                                                    // runs nothing
    dispatch($request = null, $response = null, $send_response = true, $capture = Router::DISPATCH_NO_CAPTURE)
                                                    // Run the matching routes
    handle($request, $response = null)              // Run the matching routes and return the response; sends nothing,
                                                    // unless a callback calls send() or file()
    routes()                                        // Return the route collection, named routes keyed by name
    getPathFor($route_name, $params = null, $flatten_regex = true) // Build the path of a named route
    useRouteCache($file)                            // Load the route cache file; true: skip the route file (see Route
                                                    // cache)
    routeCacheState()                               // What the route cache did: a RouteCacheState case
    Router::clearRouteCache($file, $logger = null)  // Delete the route cache file; false when it is still there
    setLogger($logger)                              // The PSR-3 logger for the route cache warnings and notices
    request()                                       // Return the request
    response()                                      // Return the response
    service()                                       // Return the service provider
    app()                                           // Return the app
    onError($callback)                              // Handle an exception: callback($router, $message,
                                                    // $exception_class, $exception). It returns true when it
                                                    // handled it; if not, the exception leaves dispatch()
    onHttpError($callback)                          // Handle an HTTP error: callback($code, $router, $http_exception)
    afterDispatch($callback)                        // Run a callback after the dispatch: callback($router)
    skipThis()                                      // Hand the request to the next matching route
    skipRemaining()                                 // Run no more routes for this request
    abort($code = null)                             // Stop the dispatch; with $code, answer with that HTTP error

// Route callbacks receive, in order:
//     $request, $response, $service, $app, $router
// A Route passed to onHttpError() gets the same args, and no exception. On a 405 the Allow header is set.
// dispatch() capture modes, for the route output (echo):
//     Router::DISPATCH_NO_CAPTURE (default; no buffer: the output goes out before the headers),
//     DISPATCH_CAPTURE_AND_RETURN, DISPATCH_CAPTURE_AND_REPLACE,
//     DISPATCH_CAPTURE_AND_PREPEND (the output goes out after the headers), DISPATCH_CAPTURE_AND_APPEND

$request->
    Request::createFromGlobals()        // Build a request from $_GET, $_POST, $_COOKIE, $_SERVER and $_FILES
    id($hash = true)                    // Get a unique ID for the request
    paramsGet()                         // Return the GET parameter collection (read-only, like the six below)
    paramsPost()                        // Return the POST parameter collection
    paramsNamed()                       // Return the named parameter collection
    withParamsNamed($params)            // Return a copy of the request whose named params are $params
    cookies()                           // Return the cookies collection
    server()                            // Return the server collection
    headers()                           // Return the headers collection
    files()                             // Return the files collection
    attributes()                        // Return the mutable bag for values computed while handling the request
    body()                              // Get the request body
    params()                            // Return all parameters (cookies, GET, POST, named; the last one wins)
    params($mask = null, $fill_with_nulls = true)   // Return the parameters in the mask array - extract() friendly
    param($key, $default = null)        // Get a request parameter (named, post, get, cookie)
    isSecure()                          // Was the request sent via HTTPS?
    ip()                                // Get the request IP
    userAgent()                         // Get the request user agent
    uri()                               // Get the request URI
    pathname()                          // Get the request pathname
    httpMethod()                        // Get the request method
    httpMethod($is)                     // Check the request method, i.e. httpMethod('post') => true (case-insensitive)
    query($key, $value = null)          // Return the current URI with $key set to $value in its query string
    query($arr)                         // Return the current URI with the entries of $arr set in its query string
    <param>                             // Get a request parameter; assigning one throws ReadOnlyCollectionException

$response->
    protocolVersion($protocol_version = null)       // Get the protocol version, or set it to the passed value
    body($body = null)                              // Get the response body's content, or set it to the passed value
    status()                                        // Get the response's status object
    headers()                                       // Return the headers collection
    cookies()                                       // Return the cookies collection
    code($code = null)                              // Return the HTTP response code, or set it to the passed value
    prepend($content)                               // Prepend a string to the response body
    append($content)                                // Append a string to the response body
    isLocked()                                      // Check if the response is locked
    requireUnlocked()                               // Require that a response is unlocked
    lock()                                          // Lock the response from further modification
    unlock()                                        // Unlock the response
    sendHeaders($cookies_also = true, $override = false)  // Send the HTTP response headers (and the cookies)
    sendCookies($override = false)                  // Send the HTTP response cookies
    sendBody()                                      // Send the response body's content
    send($override = false)                         // Send the response and lock it
    isSent()                                        // Check if the response has been sent
    chunk($str = null)                              // Stream: the first call sends the headers and locks the response;
                                                    // each call sends the body and $str now
    isChunked()                                     // Check if chunk() has started streaming
    header($key, $value)                            // Set a response header
    cookie($key, $value = null, $expiry = 0)        // Set a cookie ($expiry 0: session cookie; null: 30 days); also
                                                    // $path, $domain, $secure, $httponly, $samesite
    cookie($key, '', time() - 3600)                 // Remove a cookie
    noCache()                                       // Tell the browser not to cache the response
    redirect($url, $code = 302)                     // Redirect to the specified URL and lock the response
    dump($obj)                                      // Dump an object
    file($path, $filename = null, $mimetype = null) // Send a file
    json($object, $jsonp_prefix = null)             // Set the body to JSON, or JSONP with a prefix; dispatch() sends it

$service->
    sharedData()                                    // Return the shared data collection
    startSession()                                  // Start a session and return its ID
    flash($msg, $type = 'info', $params = array())  // Set a flash message
    flashInfo($msg, $params = array())              // Set an 'info' flash message
    flashes($type = null)                           // Retrieve and clears all flashes of $type
    markdown($str, $args = array())                 // Return a string formatted with markdown (the input is
                                                    // HTML-escaped)
    escape($str, $flags = ENT_QUOTES)               // Escape a string
    refresh()                                       // Redirect to the current URL
    back()                                          // Redirect to the referer
    layout($layout = null)                          // Get the view layout, or set it to the passed value
    yieldView()                                     // Call inside the layout to render the view content
    render($view, $data = array())                  // Render a view or partial (in the scope of $service)
    partial($view, $data = array())                 // Render a partial without a layout (in the scope of $service)
    addValidator($method, $callback)                // Add a custom validator method
    validate($string, $err = null)                  // Validate a string (with a custom error message)
    validateParam($param, $err = null)              // Validate a param
    <property>                                      // Get / Set a shared data value

$app->
    register($name, $closure)                       // Register a lazy service: built on first use, then shared
    <name>                                          // Get a registered service
    <name>($arg1, ...)                              // Same, the first time builds it with the args (passed as one
                                                    // array)

$validator->
    notNull()                           // The string must not be null or empty
    isLen($length)                      // The string must be the exact length
    isLen($min, $max)                   // The string must be between $min and $max length (inclusive)
    isInt()                             // Check for a valid integer
    isFloat()                           // Check for a valid float/decimal
    isEmail()                           // Check for a valid email
    isUrl()                             // Check for a valid URL
    isIp()                              // Check for a valid IP
    isRemoteIp()                        // Check for a valid public IP (no private or reserved range)
    isAlpha()                           // Check for a-z (case insensitive)
    isAlnum()                           // Check for alphanumeric characters
    contains($needle)                   // Check if the string contains $needle
    isChars($chars)                     // Validate against a character list
    isRegex($pattern)                   // Validate against a regular expression, delimiters and modifiers included:
                                        // isRegex('/^a/i')
    notRegex($pattern)                  // The string must not match the regular expression
    is<Validator>()                     // Validate against a custom validator
    not<Validator>()                    // The validator can't match
    <Validator>()                       // Alias for is<Validator>()
```
