//go:build !windows

package main

import "os"

// tieToThis does nothing here: a program that is told to end (SIGTERM) stops its server first, see stopChild.
func tieToThis(*os.Process) {}
