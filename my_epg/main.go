package main

/*
 * epg-sync
 *
 * Merges and deduplicates all XMLTV files in a given directory into a single
 * epg.xml output file. Channels are deduped by ID (first file wins).
 * Programmes are deduped by channel ID + start time.
 *
 * Build:
 *   sudo go build -o epg-sync main.go && sudo mv epg-sync /usr/local/bin/epg-sync
 *
 * Usage:
 *   epg-sync --input /path/to/xmltv --output /path/to/epg.xml
 *
 * @since   2.0
 * @author  Kevin Pirnie <me@kpirnie.com>
 * @package KPTV
 */

import (
	"bufio"
	"compress/gzip"
	"encoding/xml"
	"flag"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"time"
)

// ---------------------------------------------------------------------------
// CLI flags
// ---------------------------------------------------------------------------

// progKey is the dedup key for programmes
type progKey struct {
	Channel string
	Start   string
}

// multiFlag allows a flag to be specified multiple times
type multiFlag []string

func (m *multiFlag) String() string     { return strings.Join(*m, ",") }
func (m *multiFlag) Set(v string) error { *m = append(*m, v); return nil }

// ---------------------------------------------------------------------------
// XMLTV streaming merge
// ---------------------------------------------------------------------------

const maxSourceBytes int64 = 512 << 20

// mergeEPGFiles publishes an XMLTV document only after all selected passes succeed.
func mergeEPGFiles(srcFiles []string, outPath string) error {
	type source struct {
		path string
		info os.FileInfo
	}
	valid := make([]source, 0, len(srcFiles))
	for _, path := range srcFiles {
		info, err := os.Stat(path)
		if err == nil {
			err = scanXMLTV(path, info, "", nil)
		}
		if err != nil {
			log.Printf("Skipping invalid XMLTV source %s: %v", path, err)
			continue
		}
		valid = append(valid, source{path: path, info: info})
	}
	if len(valid) == 0 {
		return fmt.Errorf("no valid XMLTV sources")
	}

	dir := filepath.Dir(outPath)
	tmp, err := os.CreateTemp(dir, "epg-merge-*.xml.tmp")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	defer tmp.Close()

	w := bufio.NewWriterSize(tmp, 1<<20)
	if _, err := w.WriteString(xml.Header); err != nil {
		return err
	}
	enc := xml.NewEncoder(w)
	root := xml.StartElement{
		Name: xml.Name{Local: "tv"},
		Attr: []xml.Attr{{Name: xml.Name{Local: "generator-info-name"}, Value: "KPTV EPG Sync"}},
	}
	if err := enc.EncodeToken(root); err != nil {
		return err
	}

	channels := make(map[string]string)
	programmes := make(map[progKey]struct{})

	for _, tag := range []string{"channel", "programme"} {
		log.Printf("Merge pass: %s", tag)
		for _, src := range valid {
			err := scanXMLTV(src.path, src.info, tag, func(dec *xml.Decoder, start xml.StartElement) error {
				switch tag {
				case "channel":
					id := strings.TrimSpace(attribute(start, "id"))
					key := strings.ToLower(id)
					if _, seen := channels[key]; id == "" || seen {
						return dec.Skip()
					}
					channels[key] = id
					setAttribute(start, "id", id)
				case "programme":
					channel := channels[strings.ToLower(strings.TrimSpace(attribute(start, "channel")))]
					startTime := strings.Join(strings.Fields(attribute(start, "start")), " ")
					key := progKey{Channel: channel, Start: programmeStartKey(startTime)}
					if _, seen := programmes[key]; channel == "" || startTime == "" || seen {
						return dec.Skip()
					}
					programmes[key] = struct{}{}
					setAttribute(start, "channel", channel)
					setAttribute(start, "start", startTime)
				}
				if err := enc.EncodeToken(xml.CharData("\n  ")); err != nil {
					return err
				}
				return copyElement(dec, enc, start)
			})
			if err != nil {
				return fmt.Errorf("could not merge %s: %w", src.path, err)
			}
		}
	}

	if err := enc.EncodeToken(xml.CharData("\n")); err != nil {
		return err
	}
	if err := enc.EncodeToken(root.End()); err != nil {
		return err
	}
	if err := enc.Close(); err != nil {
		return err
	}
	if err := w.WriteByte('\n'); err != nil {
		return err
	}
	if err := w.Flush(); err != nil {
		return err
	}

	// Match the parent's ownership where permitted and publish in one rename.
	if fi, err := os.Stat(dir); err == nil {
		if st, ok := fi.Sys().(*syscall.Stat_t); ok {
			_ = tmp.Chown(int(st.Uid), int(st.Gid))
		}
	}
	if err := tmp.Chmod(0644); err != nil {
		return err
	}
	if err := tmp.Sync(); err != nil {
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}

	return os.Rename(tmp.Name(), outPath)
}

// scanXMLTV checks for a single tv root and visits direct children of that root.
func scanXMLTV(path string, expected os.FileInfo, tag string, visit func(*xml.Decoder, xml.StartElement) error) error {
	// Open without blocking so a named pipe cannot stall the regular-file check.
	file, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NONBLOCK, 0)
	if err != nil {
		return err
	}
	defer file.Close()

	info, err := file.Stat()
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() || info.Size() > maxSourceBytes {
		return fmt.Errorf("source must be a regular XML file no larger than %d bytes", maxSourceBytes)
	}

	if !sameXMLTVSource(expected, info) {
		return fmt.Errorf("XMLTV source changed between merge passes")
	}

	input := &io.LimitedReader{R: file, N: maxSourceBytes + 1}
	reader := bufio.NewReader(input)
	if prefix, err := reader.Peek(3); err == nil && string(prefix) == "\xef\xbb\xbf" {
		_, _ = reader.Discard(3)
	}
	dec := xml.NewDecoder(reader)
	var seenRoot, insideRoot bool

	for {
		token, err := dec.Token()
		if err == io.EOF {
			if !seenRoot || insideRoot {
				return fmt.Errorf("missing or incomplete XMLTV root")
			}
			if input.N == 0 {
				return fmt.Errorf("XMLTV source exceeded %d bytes", maxSourceBytes)
			}
			current, err := file.Stat()
			if err != nil {
				return err
			}
			if !sameXMLTVSource(info, current) {
				return fmt.Errorf("XMLTV source changed while being read")
			}
			return nil
		}
		if err != nil {
			return err
		}

		switch t := token.(type) {
		case xml.StartElement:
			if !insideRoot {
				if seenRoot || t.Name != (xml.Name{Local: "tv"}) {
					return fmt.Errorf("expected a single <tv> root")
				}
				seenRoot, insideRoot = true, true
				continue
			}

			if t.Name == (xml.Name{Local: tag}) && visit != nil {
				err = visit(dec, t)
			} else {
				err = dec.Skip()
			}
			if err != nil {
				return err
			}
		case xml.EndElement:
			insideRoot = false
		case xml.CharData:
			if strings.TrimSpace(string(t)) != "" {
				return fmt.Errorf("unexpected text outside an XMLTV element")
			}
		}
	}
}

func sameXMLTVSource(first, second os.FileInfo) bool {
	return os.SameFile(first, second) && first.Size() == second.Size() && first.ModTime().Equal(second.ModTime())
}

// programmeStartKey matches fully specified times across source time zones.
func programmeStartKey(start string) string {
	const timestamp = "20060102150405"
	if len(start) == len(timestamp) {
		start += " +0000"
	}
	if parsed, err := time.Parse(timestamp+" -0700", start); err == nil {
		return parsed.UTC().Format(timestamp + " -0700")
	}
	return start
}

func attribute(element xml.StartElement, name string) string {
	for _, attr := range element.Attr {
		if attr.Name == (xml.Name{Local: name}) {
			return attr.Value
		}
	}
	return ""
}

func setAttribute(element xml.StartElement, name, value string) {
	for i := range element.Attr {
		if element.Attr[i].Name == (xml.Name{Local: name}) {
			element.Attr[i].Value = value
			return
		}
	}
}

// copyElement streams a complete element through the XML encoder.
func copyElement(dec *xml.Decoder, enc *xml.Encoder, start xml.StartElement) error {
	if err := encodeStart(enc, start); err != nil {
		return err
	}

	for depth := 1; depth > 0; {
		token, err := dec.Token()
		if err != nil {
			return err
		}

		switch t := token.(type) {
		case xml.StartElement:
			depth++
			err = encodeStart(enc, t)
		case xml.EndElement:
			depth--
			err = enc.EncodeToken(t)
		case xml.Directive:
			return fmt.Errorf("unexpected XML directive in <%s>", start.Name.Local)
		default:
			err = enc.EncodeToken(token)
		}
		if err != nil {
			return err
		}
	}

	return nil
}

func encodeStart(enc *xml.Encoder, start xml.StartElement) error {
	// The encoder writes namespace declarations for expanded names.
	attrs := start.Attr[:0]
	for _, attr := range start.Attr {
		if attr.Name.Space == "xmlns" || attr.Name == (xml.Name{Local: "xmlns"}) {
			continue
		}
		attrs = append(attrs, attr)
	}
	start.Attr = attrs
	return enc.EncodeToken(start)
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

func main() {
	if err := run(); err != nil {
		log.Fatal(err)
	}
}

func run() error {
	var (
		inputPath  string
		outputPath string
		extraURLs  multiFlag
		userAgent  string
	)

	flag.Var(&extraURLs, "extra-url", "Remote XMLTV URL to include (repeatable)")
	flag.StringVar(&inputPath, "input", "", "Directory containing local XMLTV files")
	flag.StringVar(&outputPath, "output", "", "Output path for merged epg.xml (required)")
	flag.StringVar(&userAgent, "user-agent", "", "Optional User-Agent header for remote downloads")
	flag.Parse()

	if outputPath == "" {
		return fmt.Errorf("--output is required")
	}
	if inputPath == "" && len(extraURLs) == 0 {
		return fmt.Errorf("--input or --extra-url is required")
	}

	var srcFiles []string
	if inputPath != "" {
		entries, err := os.ReadDir(inputPath)
		if err != nil {
			return fmt.Errorf("could not read input directory: %w", err)
		}
		out, err := filepath.Abs(outputPath)
		if err != nil {
			return err
		}
		outputInfo, _ := os.Stat(out)

		for _, entry := range entries {
			if entry.IsDir() || !strings.EqualFold(filepath.Ext(entry.Name()), ".xml") {
				continue
			}

			path, err := filepath.Abs(filepath.Join(inputPath, entry.Name()))
			if err != nil {
				return err
			}
			info, err := os.Stat(path)
			if path == out || (err == nil && outputInfo != nil && os.SameFile(info, outputInfo)) {
				continue
			}
			srcFiles = append(srcFiles, path)
		}
	}

	for i, url := range extraURLs {
		path, err := downloadToTemp(url, filepath.Dir(outputPath), userAgent)
		if err != nil {
			log.Printf("Warning: remote source %d failed: %v", i+1, err)
			continue
		}
		defer os.Remove(path)
		srcFiles = append(srcFiles, path)
	}

	start := time.Now()
	log.Printf("Merging %d source file(s)...", len(srcFiles))

	if err := mergeEPGFiles(srcFiles, outputPath); err != nil {
		return fmt.Errorf("merge failed: %w", err)
	}

	log.Printf("Done in %.1fs — EPG written to %s", time.Since(start).Seconds(), outputPath)
	return nil
}

// downloadToTemp fetches a remote XMLTV URL to a temp file and returns the path.
func downloadToTemp(url, dir, userAgent string) (string, error) {
	client := &http.Client{Timeout: 5 * time.Minute}
	req, err := http.NewRequest(http.MethodGet, url, nil)
	if err != nil {
		return "", fmt.Errorf("invalid remote XMLTV URL")
	}
	if userAgent != "" {
		req.Header.Set("User-Agent", userAgent)
	}
	resp, err := client.Do(req)
	if err != nil {
		return "", fmt.Errorf("remote XMLTV request failed")
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		return "", fmt.Errorf("HTTP %d", resp.StatusCode)
	}
	if resp.ContentLength > maxSourceBytes {
		return "", fmt.Errorf("download exceeds %d bytes", maxSourceBytes)
	}

	tmp, err := os.CreateTemp(dir, "epg-extra-*.xml.tmp")
	if err != nil {
		return "", err
	}
	keep := false
	defer func() {
		_ = tmp.Close()
		if !keep {
			_ = os.Remove(tmp.Name())
		}
	}()

	// Some sources send gzip without a Content-Encoding header.
	limited := &io.LimitedReader{R: resp.Body, N: maxSourceBytes + 1}
	br := bufio.NewReader(limited)
	var src io.Reader = br
	gzipped := false
	if magic, err := br.Peek(2); err == nil && magic[0] == 0x1f && magic[1] == 0x8b {
		gz, err := gzip.NewReader(br)
		if err != nil {
			return "", err
		}
		defer gz.Close()
		src = gz
		gzipped = true
	}

	n, err := io.Copy(tmp, io.LimitReader(src, maxSourceBytes+1))
	if err != nil {
		return "", err
	}
	if n > maxSourceBytes || limited.N == 0 {
		return "", fmt.Errorf("download exceeds %d bytes", maxSourceBytes)
	}
	if !gzipped && resp.ContentLength >= 0 && n != resp.ContentLength {
		return "", fmt.Errorf("truncated download: got %d of %d bytes", n, resp.ContentLength)
	}
	if err := tmp.Close(); err != nil {
		return "", err
	}

	keep = true
	return tmp.Name(), nil
}
