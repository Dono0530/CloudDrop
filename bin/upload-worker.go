// CloudDrop private worker. stdin contains a single ephemeral key and chunk.
// stdout receives CDTMP02. stderr receives the hexadecimal digest on success.
package main

import (
	"crypto/aes"
	"crypto/cipher"
	"crypto/rand"
	"crypto/sha256"
	"encoding/binary"
	"fmt"
	"io"
	"os"
)

func check(err error) {
	if err != nil {
		os.Exit(1)
	}
}

func main() {
	var h struct {
		Key     [32]byte
		Index   uint32
		Size    uint64
		Context uint16
	}
	check(binary.Read(os.Stdin, binary.BigEndian, &h))
	if h.Size == 0 || h.Size > 32<<20 || h.Context == 0 || h.Context > 1024 {
		os.Exit(2)
	}
	ctx := make([]byte, h.Context)
	_, err := io.ReadFull(os.Stdin, ctx)
	check(err)
	block, err := aes.NewCipher(h.Key[:])
	check(err)
	gcm, err := cipher.NewGCM(block)
	check(err)
	const size = 65536
	write := func(p []byte) { _, e := os.Stdout.Write(p); check(e) }
	write([]byte("CDTMP02\x00"))
	check(binary.Write(os.Stdout, binary.BigEndian, uint32(size)))
	check(binary.Write(os.Stdout, binary.BigEndian, h.Size))
	hash := sha256.New()
	buf := make([]byte, size)
	nonce := make([]byte, gcm.NonceSize())
	for i := 0; h.Size > 0; i++ {
		if h.Size < size {
			buf = buf[:h.Size]
		}
		_, err = io.ReadFull(os.Stdin, buf)
		check(err)
		hash.Write(buf)
		_, err = rand.Read(nonce)
		check(err)
		aad := fmt.Appendf(nil, "clouddrop:v1:upload:%s:%d:%d", ctx, h.Index, i)
		sealed := gcm.Seal(nil, nonce, buf, aad)
		write(nonce)
		write(sealed[len(buf):])
		write(sealed[:len(buf)])
		h.Size -= uint64(len(buf))
	}
	if n, e := os.Stdin.Read(buf[:1]); n != 0 || e != io.EOF {
		os.Exit(3)
	}
	fmt.Fprintf(os.Stderr, "%x", hash.Sum(nil))
}
